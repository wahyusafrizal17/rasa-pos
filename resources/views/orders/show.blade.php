@extends('layouts.app')
@section('title', $order->order_number)
@section('breadcrumb', 'Sales Orders')
@section('content')
    @php
        $itemCount = $order->items->count();
        $canCancel = auth()->user()?->can('orders.cancel') || auth()->user()?->can('orders.manage');
    @endphp

    <div class="grid gap-4 lg:grid-cols-3">
        <div class="space-y-4 lg:col-span-2">
            <div class="card overflow-hidden">
                <div class="card-header">
                    <div>
                        <h5 class="card-header-title">Informasi order</h5>
                        <p class="card-header-subtitle">{{ $order->outlet?->name }} · {{ wib($order->created_at) }}</p>
                    </div>
                    <div class="card-header-actions">
                        <x-status :value="$order->status->color()">{{ $order->status->label() }}</x-status>
                        <x-status :value="$order->payment_status->color()">{{ $order->payment_status->label() }}</x-status>
                    </div>
                </div>
                <div class="space-y-4 px-6 pb-6">
                    <div class="grid gap-4 sm:grid-cols-3">
                        <div>
                            <p class="stat-kicker mb-1.5">Pelanggan</p>
                            <div class="rounded-lg bg-[#f4f4f4] px-3.5 py-2.5 text-sm font-medium">{{ $order->customer?->name ?? 'Walk-in' }}</div>
                        </div>
                        <div>
                            <p class="stat-kicker mb-1.5">No HP</p>
                            <div class="rounded-lg bg-[#f4f4f4] px-3.5 py-2.5 text-sm font-medium">{{ $order->customer?->phone ?: '—' }}</div>
                        </div>
                        <div>
                            <p class="stat-kicker mb-1.5">Tipe</p>
                            <div class="rounded-lg bg-[#f4f4f4] px-3.5 py-2.5 text-sm font-medium">{{ $order->order_type?->label() ?? '—' }}</div>
                        </div>
                        <div>
                            <p class="stat-kicker mb-1.5">Channel</p>
                            <div class="rounded-lg bg-[#f4f4f4] px-3.5 py-2.5 text-sm font-medium">{{ $order->channel?->label() ?? '—' }}</div>
                        </div>
                        <div>
                            <p class="stat-kicker mb-1.5">Kasir</p>
                            <div class="rounded-lg bg-[#f4f4f4] px-3.5 py-2.5 text-sm font-medium">{{ $order->user?->name ?? '—' }}</div>
                        </div>
                        <div>
                            <p class="stat-kicker mb-1.5">ETA</p>
                            <div class="rounded-lg bg-[#f4f4f4] px-3.5 py-2.5 text-sm font-medium">{{ $order->estimated_ready_at?->format('H:i') ?? '—' }}</div>
                        </div>
                    </div>
                    @if ($order->customer?->address)
                        <div>
                            <p class="stat-kicker mb-1.5">Alamat</p>
                            <div class="rounded-lg bg-[#f4f4f4] px-3.5 py-2.5 text-sm font-medium">{{ $order->customer->address }}</div>
                        </div>
                    @endif

                    <div class="flex gap-4 rounded-xl bg-[#f6f6f6] p-4">
                        <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-brand text-white">
                            <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M4 10h16M6 10V7a2 2 0 012-2h8a2 2 0 012 2v3M5 10v8h14v-8M9 14h6"/></svg>
                        </span>
                        <div class="grid min-w-0 flex-1 gap-4 sm:grid-cols-3">
                            <div>
                                <p class="stat-kicker">Outlet</p>
                                <p class="mt-1 text-sm font-semibold">{{ $order->outlet?->name ?? '—' }}</p>
                            </div>
                            <div>
                                <p class="stat-kicker">Meja</p>
                                <p class="mt-1 text-sm font-semibold">{{ $order->table?->code ?? '—' }}</p>
                            </div>
                            <div>
                                <p class="stat-kicker">Tamu</p>
                                <p class="mt-1 text-sm font-semibold">{{ $order->guest_count ?: '—' }}</p>
                            </div>
                        </div>
                    </div>
                    @if ($order->notes)
                        <p class="rounded-xl bg-[#fff8f0] px-4 py-3 text-sm text-[#9a6b2f]">{{ $order->notes }}</p>
                    @endif
                    @if ($order->zoho_error && ! $order->zoho_payment_id)
                        <div class="rounded-xl border border-[#f3c9c7] bg-[#fdf1f0] px-4 py-3 text-sm text-[#8a1f1b]">
                            <p class="font-semibold">Gagal terkirim ke Zoho Books</p>
                            <p class="mt-1 whitespace-pre-line break-words">{{ $order->zoho_error }}</p>
                            <p class="mt-2 text-xs text-[#b05a56]">Percobaan terakhir {{ wib($order->zoho_error_at) }}. Kirim ulang lewat tombol "Kirim yang belum terkirim" di halaman Sales Orders.</p>
                        </div>
                    @endif
                    @if ($order->status === \App\Enums\OrderStatus::Cancelled)
                        <div class="rounded-xl border border-[#f3c9c7] bg-[#fdf1f0] px-4 py-3 text-sm text-[#8a1f1b]">
                            <p class="font-semibold">Order dibatalkan</p>
                            <dl class="mt-2 grid gap-x-4 gap-y-1 sm:grid-cols-[auto_1fr]">
                                <dt class="text-[#b05a56]">Alasan</dt>
                                <dd class="font-medium">{{ $order->cancel_reason ?: '—' }}</dd>
                                <dt class="text-[#b05a56]">Dibatalkan oleh</dt>
                                <dd class="font-medium">{{ $cancelledBy?->name ?? '—' }}</dd>
                                <dt class="text-[#b05a56]">Waktu</dt>
                                <dd class="font-medium">{{ $order->cancelled_at ? wib($order->cancelled_at) : '—' }}</dd>
                            </dl>
                            @if ($order->payment_status === \App\Enums\PaymentStatus::Paid)
                                <p class="mt-2 text-xs">Order ini sudah lunas sebelum dibatalkan. Pembayaran belum dikembalikan di sistem.</p>
                            @endif
                        </div>
                    @endif
                </div>
            </div>

            <div class="card overflow-hidden">
                <div class="card-header">
                    <div>
                        <h5 class="card-header-title">Daftar item</h5>
                        <p class="card-header-subtitle">Produk yang dipesan pada order ini</p>
                    </div>
                    <span class="badge-soft">{{ $itemCount }} item</span>
                </div>
                <div class="table-wrap">
                    <table class="list-table">
                        <thead>
                            <tr>
                                <th class="col-no">No.</th>
                                <th>Produk</th>
                                <th>Qty</th>
                                <th>Harga</th>
                                <th>Diskon</th>
                                <th>Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($order->items as $item)
                                <tr>
                                    <td class="col-no">{{ $loop->iteration }}</td>
                                    <td>
                                        <p class="font-semibold">{{ $item->parent_id ? '+ ' : '' }}{{ $item->name }}</p>
                                        @if ($item->notes)
                                            <p class="text-xs text-muted">{{ $item->notes }}</p>
                                        @endif
                                        <p class="text-xs text-muted">{{ $item->product?->sku }}</p>
                                        @if ($item->batch)
                                            <p class="text-xs text-muted">Batch {{ $item->batch->batch_number }}</p>
                                        @endif
                                    </td>
                                    <td>{{ number_format($item->quantity, 0) }}</td>
                                    <td>{{ money($item->unit_price) }}</td>
                                    <td class="{{ $item->discount_amount > 0 ? 'font-medium text-[#ff9f43]' : 'text-muted' }}">{{ money($item->discount_amount) }}</td>
                                    <td class="font-semibold">{{ money($item->total) }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="py-16 text-center text-sm text-muted">Tidak ada item pada order ini.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="card overflow-hidden">
                <div class="card-header">
                    <div>
                        <h5 class="card-header-title">Pembayaran</h5>
                        <p class="card-header-subtitle">Metode dan nominal yang tercatat</p>
                    </div>
                    <span class="badge-soft">{{ $order->payments->count() }} transaksi</span>
                </div>
                <div class="space-y-3 px-6 pb-6">
                    @forelse ($order->payments as $payment)
                        <div class="flex items-center justify-between rounded-xl bg-[#f6f6f6] px-4 py-3 text-sm">
                            <div>
                                <p class="font-semibold">{{ $payment->method?->label() ?? $payment->method }}</p>
                                <p class="text-xs text-muted">
                                    {{ wib($payment->created_at) }}
                                    @if ($payment->reference) · Ref {{ $payment->reference }} @endif
                                </p>
                                @if ($payment->method === \App\Enums\PaymentMethod::Compliment)
                                    <p class="text-xs text-muted">Tamu {{ $order->compliment_guest ?? '-' }} · {{ $order->compliment_reason ?? '-' }}</p>
                                @endif
                            </div>
                            <div class="text-right">
                                <p class="font-semibold">{{ money($payment->amount) }}</p>
                                <p class="text-xs text-muted">Tendered {{ money($payment->tendered) }} · Change {{ money($payment->change_amount) }}</p>
                            </div>
                        </div>
                    @empty
                        <div class="rounded-xl bg-[#f6f6f6] px-4 py-10 text-center text-sm text-muted">Belum ada pembayaran tercatat.</div>
                    @endforelse
                </div>
            </div>
        </div>

        <div class="space-y-4">
            <div class="card overflow-hidden">
                <div class="card-header">
                    <div>
                        <h5 class="card-header-title">Ringkasan</h5>
                        <p class="card-header-subtitle">Perhitungan total order</p>
                    </div>
                </div>
                <div class="space-y-3 px-6 pb-6 text-sm">
                    <div class="flex justify-between text-muted"><span>Subtotal</span><span class="font-medium text-heading">{{ money($order->subtotal) }}</span></div>
                    <div class="flex justify-between text-muted"><span>Diskon {{ $order->is_compliment ? 'Compliment' : $order->discount?->name }}</span><span class="font-medium {{ $order->discount_amount > 0 ? 'text-[#ff9f43]' : 'text-heading' }}">{{ money($order->discount_amount) }}</span></div>
                    <div class="flex justify-between text-muted"><span>Pajak</span><span class="font-medium text-heading">{{ money($order->tax_amount) }}</span></div>
                    <div class="flex justify-between text-muted"><span>Service</span><span class="font-medium text-heading">{{ money($order->service_charge) }}</span></div>
                    <div class="flex justify-between text-muted"><span>Terbayar</span><span class="font-medium text-heading">{{ money($order->paidTotal()) }}</span></div>
                    <div class="flex justify-between text-muted"><span>Sisa</span><span class="font-medium text-heading">{{ money($order->balanceDue()) }}</span></div>
                    <div class="flex items-center justify-between rounded-lg bg-heading px-4 py-3 text-white">
                        <span class="text-sm font-medium">Total bayar</span>
                        <span class="text-lg font-semibold">{{ money($order->grand_total) }}</span>
                    </div>
                </div>
            </div>

            @if ($zoho)
                <div class="card overflow-hidden">
                    <div class="card-header">
                        <div>
                            <h5 class="card-header-title">Zoho Books</h5>
                            <p class="card-header-subtitle">Status pengiriman order ini</p>
                        </div>
                    </div>
                    <div class="space-y-3 px-6 pb-6 text-sm">
                        @foreach (['Sales Order' => $order->zoho_salesorder_id, 'Invoice' => $order->zoho_invoice_id, 'Pembayaran' => $order->zoho_payment_id] as $label => $zohoId)
                            <div class="flex items-center justify-between text-muted">
                                <span>{{ $label }}</span>
                                <x-status :value="$zohoId ? 'green' : 'gray'">{{ $zohoId ? 'Terkirim' : 'Belum' }}</x-status>
                            </div>
                        @endforeach
                        @if ($zoho['pending'])
                            <form method="POST" action="{{ route('orders.zoho-push', $order) }}" data-zoho-confirm="push" data-order="{{ $order->order_number }}">
                                @csrf
                                <button type="submit" class="btn-add w-full" @disabled($zoho['busy'])>Kirim ke Zoho</button>
                            </form>
                            @if ($zoho['busy'])
                                <p class="text-xs text-muted">Push ulang massal sedang berjalan, tunggu selesai.</p>
                            @else
                                <p class="text-xs text-muted">Melanjutkan tahap yang belum terkirim, tidak membuat dokumen dobel.</p>
                            @endif
                        @elseif ($zoho['pushable'])
                            <form method="POST" action="{{ route('orders.zoho-resend', $order) }}" data-zoho-confirm="resend" data-order="{{ $order->order_number }}">
                                @csrf
                                <button type="submit" class="btn-ghost w-full" @disabled($zoho['busy'])>Kirim ulang ke Zoho</button>
                            </form>
                            <p class="text-xs text-muted">Dokumen lama di Zoho dihapus lalu dibuat ulang dari data POS terbaru, jadi tidak dobel.</p>
                        @endif
                    </div>
                </div>
            @endif

            <div class="space-y-2">
                <p class="stat-kicker px-1">Invoice</p>
                @if ($order->payment_status === \App\Enums\PaymentStatus::Paid)
                    <a href="{{ route('pos.receipt', $order) }}" class="btn-add w-full">
                        <svg fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M6 9V3h12v6M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2M6 14h12v7H6v-7z"/></svg>
                        Cetak invoice
                    </a>
                @endif
                @if ($order->canBeCancelled() && $canCancel)
                    <form id="cancel-order-form" method="POST" action="{{ route('pos.cancel', $order) }}">
                        @csrf
                        <input type="hidden" name="reason">
                        <button id="cancel-order-btn" class="btn-ghost w-full text-brand hover:bg-brand-soft" style="border-color: #6f1715" type="button">Cancel order</button>
                    </form>
                @elseif ($order->status->isOpen() && $order->hasPayment() && $canCancel)
                    <p class="rounded-xl bg-[#f6f6f6] px-4 py-3 text-xs text-muted">Order sudah dibayar sehingga tidak dapat dibatalkan.</p>
                @endif
            </div>
        </div>
    </div>
@endsection

@include('orders.partials.zoho-confirm')

@push('scripts')
    <script>
        document.getElementById('cancel-order-btn')?.addEventListener('click', async () => {
            const { value, isConfirmed } = await Swal.fire({
                title: 'Batalkan order?',
                text: 'Masukkan alasan pembatalan.',
                input: 'text',
                inputPlaceholder: 'Alasan pembatalan',
                inputAttributes: { maxlength: 255 },
                showCancelButton: true,
                confirmButtonText: 'Ya, batalkan',
                cancelButtonText: 'Tutup',
                confirmButtonColor: '#ef4444',
                inputValidator: (v) => !String(v || '').trim() && 'Alasan wajib diisi.',
            });
            if (! isConfirmed) return;
            const form = document.getElementById('cancel-order-form');
            form.reason.value = String(value).trim();
            form.submit();
        });
    </script>
@endpush
