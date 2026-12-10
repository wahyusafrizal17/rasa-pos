<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

class ZohoBooksPush
{
    protected const SENDABLE = [PaymentStatus::Paid, PaymentStatus::Partial, PaymentStatus::Unpaid];

    /** @var array<string, true> item Zoho yang sudah dihapus permanen; dikirim sebagai baris tanpa item_id */
    protected array $deletedItems = [];

    /** @var array<string, string> ID item Zoho lama (sudah dihapus) => ID item baru dengan SKU sama */
    protected array $replacedItems = [];

    /** @var array<string, string> item Zoho bermasalah => keterangan, untuk pesan gagal */
    protected array $itemIssues = [];

    protected string $step = '';

    public function __construct(protected ZohoClient $zoho) {}

    /** @param  bool  $includeUnpaid  order belum lunas ikut dikirim (SO + Invoice tanpa Payment) */
    public function push(Order $order, bool $includeUnpaid = false): void
    {
        $sendable = $includeUnpaid ? self::SENDABLE : [PaymentStatus::Paid];
        if (! in_array($order->payment_status, $sendable, true) || $order->zoho_payment_id) {
            return;
        }

        if (trim((string) config('zoho.customer_id')) === '') {
            return;
        }

        $order->loadMissing(['items.product', 'outlet', 'payments', 'customer']);
        $this->deletedItems = [];
        $this->replacedItems = [];
        $this->itemIssues = [];

        try {
            if (! $order->zoho_contact_id) {
                $this->step = 'Kontak customer';
                $this->resolveContact($order);
            }

            $this->withActiveItems($order, function () use ($order) {
                if (! $order->zoho_salesorder_id) {
                    $this->step = 'Sales Order';
                    $this->createSalesOrder($order);
                }

                if (! $order->zoho_invoice_id) {
                    $this->step = 'Invoice';
                    $this->createInvoice($order);
                }

                // compliment: invoice diskon 100%, tidak ada uang masuk; belum lunas: tercatat piutang di Zoho
                if ($order->is_compliment || $order->payment_status !== PaymentStatus::Paid) {
                    return;
                }

                if (! $order->zoho_payment_id) {
                    $this->step = 'Pembayaran';
                    $this->createPayment($order, $this->alignInvoice($order));
                }
            });
        } catch (Throwable $e) {
            $message = $this->describeFailure($order, $e);
            $order->forceFill(['zoho_error' => $message, 'zoho_error_at' => now()])->saveQuietly();

            throw new RuntimeException($message, 0, $e);
        }

        if ($order->zoho_error) {
            $order->forceFill(['zoho_error' => null, 'zoho_error_at' => null])->saveQuietly();
        }
    }

    /** Pesan gagal yang bisa dibaca orang: tahap, penyebab, item yang terlibat, lalu pesan asli Zoho. */
    protected function describeFailure(Order $order, Throwable $e): string
    {
        $code = $this->zohoCode($e);
        $zohoMessage = $e instanceof RequestException
            ? (string) ($e->response->json('message') ?? $e->getMessage())
            : $e->getMessage();

        $reason = match ($code) {
            2006 => 'item di order ini nonaktif atau sudah dihapus di Zoho',
            1002 => 'item tidak ditemukan di Zoho (sudah dihapus permanen)',
            36010 => 'baris invoice tidak cocok dengan item paket (kit) di Sales Order',
            36013 => 'item di invoice berbeda dengan item di Sales Order asalnya',
            24016 => 'jumlah pembayaran POS lebih besar dari sisa tagihan invoice Zoho',
            57 => 'akses ke Zoho ditolak (token/izin)',
            default => $zohoMessage,
        };

        $names = $order->items->mapWithKeys(fn (OrderItem $item) => [
            (string) $item->product?->zoho_item_id => sprintf('%s (SKU %s)', $item->product?->name ?? 'Item #'.$item->product_id, $item->product?->sku ?: '-'),
        ]);

        $items = $this->itemIssues !== []
            ? collect($this->itemIssues)->map(fn ($issue, $id) => ($names[$id] ?? 'Zoho item '.$id).' – '.$issue)->values()
            : $names->values();

        $text = sprintf('Gagal di tahap %s: %s.', $this->step ?: 'persiapan', $reason);
        if ($items->isNotEmpty() && in_array($code, [2006, 1002, 36010], true)) {
            $text .= ' Item: '.$items->implode('; ').'.';
        } elseif ($items->isNotEmpty()) {
            $text .= ' Item di order: '.$items->implode('; ').'.';
        }
        if ($code !== null) {
            $text .= sprintf(' [Zoho %d: %s]', $code, $zohoMessage);
        }

        return $text;
    }

    /**
     * Item yang sudah di-nonaktifkan di Zoho menolak SO/Invoice (code 2006).
     * Aktifkan sementara, kirim ulang, lalu nonaktifkan lagi.
     */
    protected function withActiveItems(Order $order, callable $send): void
    {
        try {
            $send();

            return;
        } catch (Throwable $e) {
            // 2006 item nonaktif/dihapus, 1002 item tidak ada, 36010 baris tidak cocok dengan item kit di SO
            if (! in_array($this->zohoCode($e), [2006, 1002, 36010], true)) {
                throw $e;
            }
        }

        $reactivated = [];
        try {
            $skus = $order->items->mapWithKeys(fn (OrderItem $item) => [(string) $item->product?->zoho_item_id => (string) $item->product?->sku]);
            foreach ($skus->keys()->filter() as $itemId) {
                $this->step = 'Cek item di Zoho';
                $item = $this->findItem($itemId);

                if ($item === null) {
                    // ID lama dihapus; Zoho sering punya item pengganti dengan SKU yang sama
                    $item = $this->findItemBySku($skus[$itemId]);
                    if ($item === null) {
                        $this->deletedItems[$itemId] = true;
                        $this->itemIssues[$itemId] = 'sudah dihapus di Zoho dan tidak ada item lain dengan SKU sama, dikirim sebagai baris biasa';

                        continue;
                    }
                    $this->replacedItems[$itemId] = (string) $item['item_id'];
                    $this->itemIssues[$itemId] = 'ID lama sudah dihapus di Zoho, dipakai item '.($item['name'] ?? '').' dengan SKU sama';
                }

                if (($item['status'] ?? 'active') !== 'active') {
                    $activeId = (string) ($item['item_id'] ?? $itemId);
                    $prefix = isset($this->itemIssues[$itemId]) ? $this->itemIssues[$itemId].', ' : '';
                    $this->itemIssues[$itemId] = $prefix.'nonaktif di Zoho, diaktifkan sementara';
                    $this->zoho->post('/books/v3/items/'.$activeId.'/active');
                    $reactivated[] = $activeId;
                }
            }

            $send();
        } finally {
            foreach ($reactivated as $itemId) {
                try {
                    $this->zoho->post('/books/v3/items/'.$itemId.'/inactive');
                } catch (Throwable) {
                    // jangan tutupi error kirim order; item tinggal di-nonaktifkan manual
                }
            }
        }
    }

    /** Item Zoho by ID; null kalau sudah dihapus (code 1002). */
    protected function findItem(string $itemId): ?array
    {
        try {
            return $this->zoho->get('/books/v3/items/'.$itemId)['item'] ?? null;
        } catch (Throwable $e) {
            if ($this->zohoCode($e) === 1002) {
                return null;
            }
            $this->itemIssues[$itemId] = 'tidak bisa dicek di Zoho';

            throw $e;
        }
    }

    protected function findItemBySku(string $sku): ?array
    {
        if (trim($sku) === '') {
            return null;
        }

        $items = collect($this->zoho->get('/books/v3/items', ['sku' => $sku])['items'] ?? [])
            ->filter(fn ($item) => strcasecmp(trim((string) ($item['sku'] ?? '')), trim($sku)) === 0);

        return $items->firstWhere('status', 'active') ?? $items->first();
    }

    protected function zohoCode(Throwable $e): ?int
    {
        if ($e instanceof RequestException) {
            $code = $e->response->json('code');

            return $code === null ? null : (int) $code;
        }

        return preg_match('/"code":(\d+)/', $e->getMessage(), $m) ? (int) $m[1] : null;
    }

    /**
     * Invoice lama bisa beda total dengan POS (mis. dibuat saat pajak masih 10% padahal kasir 11%).
     * Selama belum ada pembayaran, samakan pajak per baris dengan POS. Mengembalikan sisa tagihan invoice.
     */
    protected function alignInvoice(Order $order): float
    {
        $expected = round((float) $order->grand_total, 2);
        $invoice = $this->zoho->get('/books/v3/invoices/'.$order->zoho_invoice_id)['invoice'] ?? [];
        $balance = round((float) ($invoice['balance'] ?? 0), 2);

        if (abs($balance - $expected) < 0.01 || ! empty($invoice['payments'])) {
            return $balance;
        }

        $current = array_values($invoice['line_items'] ?? []);
        $lines = [];
        foreach ($this->lineItems($order) as $index => $line) {
            if (isset($current[$index]['line_item_id'])) {
                $line['line_item_id'] = (string) $current[$index]['line_item_id'];
            }
            $lines[] = $line;
        }

        $updated = $this->zoho->put('/books/v3/invoices/'.$order->zoho_invoice_id, $this->withDiscount($order, [
            'customer_id' => $this->customerId($order),
            'line_items' => $lines,
        ]))['invoice'] ?? [];

        return round((float) ($updated['balance'] ?? $updated['total'] ?? $balance), 2);
    }

    public function pending(): void
    {
        $this->pendingQuery()->each(fn (Order $order) => $this->push($order));
    }

    /**
     * Order yang boleh dikirim ke Zoho. Default hanya lunas; draft, held, dan batal tidak pernah ikut.
     *
     * @param  array{from?: ?string, to?: ?string, payment_status?: ?string}  $filters  tanggal transaksi (WIB); payment_status: paid|partial|unpaid|all
     */
    public function pushableQuery(array $filters = []): Builder
    {
        $payment = $filters['payment_status'] ?? PaymentStatus::Paid->value;

        return Order::query()
            ->whereIn('payment_status', $payment === 'all' ? self::SENDABLE : [$payment])
            ->whereNotIn('status', [OrderStatus::Draft, OrderStatus::Held, OrderStatus::Cancelled])
            ->when($filters['from'] ?? null, fn ($q, $day) => $q->where('created_at', '>=', wib_day_bounds($day)[0]))
            ->when($filters['to'] ?? null, fn ($q, $day) => $q->where('created_at', '<=', wib_day_bounds($day)[1]));
    }

    /** Order yang belum selesai terkirim ke Zoho. */
    public function pendingQuery(array $filters = []): Builder
    {
        return $this->pushableQuery($filters)
            ->whereNull('zoho_payment_id')
            ->where(fn ($q) => $q->whereNull('zoho_invoice_id')
                ->orWhere(fn ($q) => $q->where('payment_status', PaymentStatus::Paid)->where('is_compliment', false)));
    }

    /** Order ini termasuk yang dikirim ke Zoho (lunas/sebagian/belum bayar, bukan draft/held/batal). */
    public function isPushable(Order $order): bool
    {
        return $this->pushableQuery(['payment_status' => 'all'])->whereKey($order->getKey())->exists();
    }

    /**
     * Kirim ulang: hapus Pembayaran, Invoice, dan Sales Order lama order ini di Zoho, lalu buat lagi dari data POS terbaru.
     * Tiap dokumen yang berhasil dihapus langsung dilupakan, jadi kalau berhenti di tengah, kirim berikutnya tetap tidak dobel.
     */
    public function resend(Order $order): void
    {
        if (! $this->isPushable($order)) {
            throw new RuntimeException('Order '.$order->order_number.' tidak termasuk order yang dikirim ke Zoho.');
        }

        foreach ([
            'zoho_payment_id' => ['/books/v3/customerpayments/', 'Pembayaran'],
            'zoho_invoice_id' => ['/books/v3/invoices/', 'Invoice'],
            'zoho_salesorder_id' => ['/books/v3/salesorders/', 'Sales Order'],
        ] as $field => [$path, $label]) {
            $zohoId = (string) $order->{$field};
            if ($zohoId === '') {
                continue;
            }

            try {
                $this->zoho->delete($path.$zohoId);
            } catch (Throwable $e) {
                $status = $e instanceof RequestException ? $e->response->status() : null;
                if ($status !== 404) { // 404: sudah dihapus manual di Zoho, cukup dilupakan
                    $zohoMessage = $e instanceof RequestException ? (string) ($e->response->json('message') ?? $e->getMessage()) : $e->getMessage();
                    $message = sprintf('Gagal kirim ulang: %s lama di Zoho tidak bisa dihapus (%s). Belum ada dokumen baru yang dibuat.', $label, $zohoMessage);
                    $order->forceFill(['zoho_error' => $message, 'zoho_error_at' => now()])->saveQuietly();

                    throw new RuntimeException($message, 0, $e);
                }
            }

            $order->forceFill([$field => null])->saveQuietly();
        }

        $this->push($order->fresh(), true);
    }

    /** Order ini boleh dan masih perlu dikirim (atau dilanjutkan) ke Zoho. */
    public function isPending(Order $order): bool
    {
        return $this->pendingQuery(['payment_status' => 'all'])->whereKey($order->getKey())->exists();
    }

    /**
     * Lupakan ID Zoho supaya order dikirim ulang dari awal (setelah data di Zoho dibersihkan).
     * ID kontak customer selalu direset: kontak dicari lagi by name, jadi aman untuk filter apa pun.
     */
    public function resetAll(array $filters = []): int
    {
        Customer::query()->whereNotNull('zoho_contact_id')->update(['zoho_contact_id' => null]);

        return $this->pushableQuery($filters)->update([
            'zoho_contact_id' => null,
            'zoho_salesorder_id' => null,
            'zoho_invoice_id' => null,
            'zoho_payment_id' => null,
        ]);
    }

    protected function sourceField(): array
    {
        return [['api_name' => 'cf_source', 'value' => config('zoho.cf_source', 'POS')]];
    }

    protected function wibDate(?\DateTimeInterface $at): string
    {
        return wib($at ?? now(), 'Y-m-d');
    }

    /**
     * Kontak Zoho sesuai nama customer di POS: pakai yang sudah ada (nama sama), kalau belum ada dibuat.
     * Order tanpa nama tetap ke kontak default ZOHO_CUSTOMER_ID.
     */
    protected function resolveContact(Order $order): void
    {
        $customer = $order->customer;
        $name = trim((string) ($customer?->name ?: $order->guest_name));

        $contactId = $customer?->zoho_contact_id;
        if (! $contactId && $name !== '') {
            $contactId = $this->findContact($name) ?? $this->createContact($name, $customer);
            $customer?->update(['zoho_contact_id' => $contactId]);
        }

        $order->update(['zoho_contact_id' => $contactId ?: (string) config('zoho.customer_id')]);
    }

    protected function findContact(string $name): ?string
    {
        $contacts = $this->zoho->get('/books/v3/contacts', [
            'contact_name' => $name,
            'contact_type' => 'customer',
        ])['contacts'] ?? [];

        foreach ($contacts as $contact) {
            if (mb_strtolower(trim((string) ($contact['contact_name'] ?? ''))) === mb_strtolower($name)) {
                return (string) $contact['contact_id'];
            }
        }

        return null;
    }

    protected function createContact(string $name, ?Customer $customer): string
    {
        $payload = array_filter([
            'contact_name' => $name,
            'contact_type' => 'customer',
            'customer_sub_type' => 'individual',
            'phone' => $customer?->phone,
            'email' => $customer?->email,
        ], fn ($value) => filled($value));

        $contactId = (string) ($this->zoho->post('/books/v3/contacts', $payload)['contact']['contact_id'] ?? '');
        if ($contactId === '') {
            throw new RuntimeException('Zoho contact for "'.$name.'" was not created');
        }

        return $contactId;
    }

    protected function customerId(Order $order): string
    {
        return (string) ($order->zoho_contact_id ?: config('zoho.customer_id'));
    }

    protected function createSalesOrder(Order $order): void
    {
        $lines = $this->lineItems($order);
        if ($lines === []) {
            throw new RuntimeException('Order '.$order->order_number.' has no Zoho items');
        }

        $payload = $this->withDiscount($order, [
            'customer_id' => $this->customerId($order),
            'date' => $this->wibDate($order->created_at),
            'reference_number' => $order->order_number,
            'custom_fields' => $this->sourceField(),
            'line_items' => $lines,
        ]);

        if ($order->outlet?->zoho_location_id) {
            $payload['location_id'] = $order->outlet->zoho_location_id;
        }

        $salesorder = $this->zoho->post('/books/v3/salesorders', $payload)['salesorder'] ?? [];
        $order->update(['zoho_salesorder_id' => (string) ($salesorder['salesorder_id'] ?? '')]);
        $this->zoho->post('/books/v3/salesorders/'.$order->zoho_salesorder_id.'/status/open');
    }

    protected function createInvoice(Order $order): void
    {
        $salesorder = $this->zoho->get('/books/v3/salesorders/'.$order->zoho_salesorder_id)['salesorder'] ?? [];
        $soLines = $salesorder['line_items'] ?? [];
        $lines = [];

        foreach ($this->lineItems($order) as $index => $line) {
            $soLine = $soLines[$index] ?? null;
            if (! $soLine) {
                continue;
            }
            // invoice wajib memakai item yang sama dengan baris SO-nya (SO bisa memakai item pengganti / kit hasil cocok nama,
            // atau baris tanpa item); Zoho menolak item yang berbeda (36013)
            unset($line['item_id'], $line['name'], $line['description']);
            $line = (filled($soLine['item_id'] ?? null)
                ? ['item_id' => (string) $soLine['item_id']]
                : ['name' => (string) ($soLine['name'] ?? ''), 'description' => (string) ($soLine['description'] ?? '')]) + $line;
            $lines[] = $line + ['salesorder_item_id' => (string) $soLine['line_item_id']];
        }

        if ($lines === []) {
            throw new RuntimeException('Zoho SO '.$order->zoho_salesorder_id.' has no line items');
        }

        $invoice = $this->zoho->post('/books/v3/invoices', $this->withDiscount($order, [
            'customer_id' => $this->customerId($order),
            'reference_number' => $order->order_number,
            'date' => $this->wibDate($order->created_at),
            'custom_fields' => $this->sourceField(),
            'line_items' => $lines,
        ]))['invoice'] ?? [];

        $order->update(['zoho_invoice_id' => (string) ($invoice['invoice_id'] ?? '')]);
        $this->zoho->post('/books/v3/invoices/'.$order->zoho_invoice_id.'/status/sent');
    }

    protected function createPayment(Order $order, float $balance): void
    {
        $method = $order->payments->sortByDesc('id')->first()?->method ?? PaymentMethod::Cash;
        $amount = round((float) $order->grand_total, 2);

        if ($amount - $balance > 1) {
            throw new RuntimeException(sprintf(
                'Total POS Rp %s beda dengan sisa tagihan invoice Zoho Rp %s, cek invoice %s',
                number_format($amount, 2, ',', '.'),
                number_format($balance, 2, ',', '.'),
                $order->zoho_invoice_id,
            ));
        }

        $payment = $this->zoho->post('/books/v3/customerpayments', [
            'customer_id' => $this->customerId($order),
            'payment_mode' => $this->paymentMode($method),
            'account_id' => (string) config('zoho.payment_account_id'),
            'amount' => $amount,
            'date' => $this->wibDate($order->payments->sortByDesc('id')->first()?->created_at ?? $order->created_at),
            'reference_number' => $order->payments->sortByDesc('id')->first()?->reference ?: $order->order_number,
            'invoices' => [[
                'invoice_id' => $order->zoho_invoice_id,
                'amount_applied' => min($amount, $balance),
            ]],
        ])['payment'] ?? [];

        $order->update(['zoho_payment_id' => (string) ($payment['payment_id'] ?? '')]);
    }

    protected function withDiscount(Order $order, array $payload): array
    {
        $discount = round((float) $order->discount_amount, 2);
        if ($discount <= 0) {
            return $payload;
        }

        $payload['discount'] = $discount;
        $payload['discount_type'] = 'entity_level';
        $payload['is_discount_before_tax'] = true;

        return $payload;
    }

    protected function lineItems(Order $order): array
    {
        $lines = [];
        foreach ($order->items as $item) {
            $itemId = (string) ($item->product?->zoho_item_id ?? '');
            if ($itemId === '') {
                continue;
            }
            $itemId = $this->replacedItems[$itemId] ?? $itemId;
            $line = isset($this->deletedItems[$itemId])
                ? [
                    'name' => (string) ($item->product?->name ?? 'Item POS'),
                    'description' => trim('Item sudah dihapus di Zoho. SKU '.($item->product?->sku ?? '-')),
                ]
                : ['item_id' => $itemId];
            $lines[] = $line + [
                'quantity' => (float) $item->quantity,
                'rate' => (float) $item->unit_price,
                'tax_id' => $this->taxId($item),
            ];
        }

        return $lines;
    }

    /** Pajak Zoho per item harus setarif dengan POS, kalau tidak total invoice beda dengan pembayaran POS. */
    protected function taxId(OrderItem $item): string
    {
        $rate = (float) $item->tax_rate;
        if ($rate <= 0) {
            return '';
        }
        if ($item->zoho_tax_id) {
            return (string) $item->zoho_tax_id;
        }

        $taxes = Cache::remember('zoho.taxes', 3600, fn () => $this->zoho->get('/books/v3/settings/taxes')['taxes'] ?? []);
        $ids = collect($taxes)
            ->filter(fn (array $tax) => abs((float) ($tax['tax_percentage'] ?? -1) - $rate) < 0.001)
            ->pluck('tax_id')
            ->map(fn ($id) => (string) $id);

        if ($ids->isEmpty()) {
            throw new RuntimeException("Pajak {$rate}% tidak ada di Zoho Books.");
        }

        $configured = (string) config('zoho.tax_id');

        return $ids->contains($configured) ? $configured : $ids->first();
    }

    /** Nama payment mode di Zoho (Settings → Payment Modes), sama dengan pilihan di kasir. */
    protected function paymentMode(PaymentMethod $method): string
    {
        return match ($method) {
            PaymentMethod::Cash => 'Cash',
            PaymentMethod::Edc => 'EDC',
            PaymentMethod::Qris => 'QRIS',
            PaymentMethod::Transfer => 'Bank Transfer',
            PaymentMethod::Compliment => 'Others',
        };
    }
}
