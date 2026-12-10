{{-- Konfirmasi SweetAlert untuk form kirim / kirim ulang ke Zoho (form[data-zoho-confirm]) --}}
@once
    @push('scripts')
        <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
        <script>
            document.addEventListener('submit', async (event) => {
                const form = event.target.closest('form[data-zoho-confirm]');
                if (! form || form.dataset.confirmed === '1') return;
                event.preventDefault();

                const resend = form.dataset.zohoConfirm === 'resend';
                const { isConfirmed } = await Swal.fire({
                    icon: resend ? 'warning' : 'question',
                    title: resend ? 'Kirim ulang ke Zoho?' : 'Kirim ke Zoho?',
                    html: resend
                        ? `Order <b>${form.dataset.order}</b> sudah terkirim.<br>Sales Order, Invoice, dan Pembayaran lama di Zoho akan <b>dihapus</b> lalu dibuat ulang dari data POS terbaru.`
                        : `Order <b>${form.dataset.order}</b> akan dikirim ke Zoho Books.<br>Tahap yang sudah terkirim tidak dibuat ulang.`,
                    showCancelButton: true,
                    confirmButtonText: resend ? 'Ya, kirim ulang' : 'Ya, kirim',
                    cancelButtonText: 'Batal',
                    confirmButtonColor: '#6f1715',
                    reverseButtons: true,
                });
                if (! isConfirmed) return;

                form.dataset.confirmed = '1';
                form.querySelectorAll('button').forEach((button) => button.disabled = true);
                Swal.fire({
                    title: resend ? 'Mengirim ulang...' : 'Mengirim...',
                    text: 'Menunggu respons Zoho, jangan tutup halaman.',
                    allowOutsideClick: false,
                    allowEscapeKey: false,
                    didOpen: () => Swal.showLoading(),
                });
                form.submit();
            });
        </script>
    @endpush
@endonce
