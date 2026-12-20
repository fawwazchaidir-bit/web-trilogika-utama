{{--
    Panel "Sinkron FMS" di halaman detail pesanan: status pengiriman pembayaran Midtrans ke sistem keuangan (invoice otomatis),
    status email invoice ke peserta, nomor invoice, alasan berhenti beserta penjelasannya, X-Request-Id, riwayat percobaan,
    dan tombol tindakan. Variabel: $fms (App\Services\Fms\FmsPanel). Panel hanya tampil bila $fms->tampil.

    Semua nilai dari database di-escape ({{ }}); lencana disusun dari konstanta dan di-escape di FmsTampilan. Payload
    (data pribadi) tidak pernah sampai ke sini. Tombol hanya kenyamanan: wewenang dijaga route, Form Request, dan FmsPenanganan.
--}}
@if ($fms->tampil)
    @php
        $waktu = fn ($nilai) => $nilai?->copy()->setTimezone('Asia/Jakarta')->translatedFormat('d M Y H:i');
    @endphp
    <div class="card mt-4" id="panel-fms">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <h4 class="mb-0">Sinkron FMS</h4>
            <a href="{{ route('admin.fms.index') }}" class="btn btn-outline-secondary btn-sm">Daftar perlu tindakan</a>
        </div>
        <div class="card-body">
            <p class="text-muted small">Pembayaran Midtrans pesanan ini dilaporkan otomatis ke sistem keuangan (FMS) untuk dibuatkan invoice, lalu invoice atau kwitansi dikirim ke email peserta.</p>

            @if (! $fms->sakelarMenyala)
                <div class="alert alert-secondary" role="status" data-fms-nonaktif>
                    <i class="bi bi-info-circle me-1"></i> Integrasi FMS sedang dimatikan (FMS_ENABLED). Baris di bawah tidak dikirim sampai integrasi dinyalakan kembali.
                </div>
            @elseif ($fms->catatanKonfigurasi !== [])
                <div class="alert alert-warning" role="alert" data-fms-konfigurasi>
                    <i class="bi bi-exclamation-triangle me-1"></i> Integrasi FMS dinyalakan tetapi konfigurasinya belum lengkap: {{ implode(', ', $fms->catatanKonfigurasi) }}. Pengiriman ditahan sampai diperbaiki.
                </div>
            @endif

            @forelse ($fms->baris as $b)
                @php
                    $o = $b->baris;
                    [$labelSinkron, $kelasSinkron] = \App\Services\Fms\FmsTampilan::sinkron($o->status_sinkron);
                    $email = \App\Services\Fms\FmsTampilan::email($o->status_email);
                @endphp
                <div class="border rounded p-3 mb-3" data-fms-baris="{{ $o->id }}" data-fms-status="{{ $o->status_sinkron }}">
                    <dl class="row mb-2">
                        <dt class="col-sm-4 col-lg-3">Status sinkron</dt>
                        <dd class="col-sm-8 col-lg-9" data-fms-status-sinkron>
                            {!! \App\Services\Fms\FmsTampilan::lencana($labelSinkron, $kelasSinkron) !!}
                            @if ($o->sent_at)<span class="small text-muted ms-1">tercatat {{ $waktu($o->sent_at) }} WIB</span>@endif
                            @if ($o->diselesaikan_at && $o->status_sinkron === \App\Models\FmsOutbox::DISMISSED)
                                <span class="small text-muted ms-1">ditandai {{ $waktu($o->diselesaikan_at) }} WIB</span>
                            @endif
                        </dd>

                        <dt class="col-sm-4 col-lg-3">Nomor invoice FMS</dt>
                        <dd class="col-sm-8 col-lg-9" data-fms-nomor>
                            {{ $o->fms_invoice_number ?: '-' }}
                            @if ($o->fms_document_type)<span class="text-muted">({{ $o->fms_document_type }})</span>@endif
                        </dd>

                        <dt class="col-sm-4 col-lg-3">Email ke peserta</dt>
                        <dd class="col-sm-8 col-lg-9" data-fms-status-email>
                            @if ($email)
                                {!! \App\Services\Fms\FmsTampilan::lencana($email[0], $email[1]) !!}
                                @if ($o->email_sent_at)<span class="small text-muted ms-1">terkirim {{ $waktu($o->email_sent_at) }} WIB</span>@endif
                                @if ($o->email_pesan_terakhir)<div class="small text-muted text-break mt-1">{{ $o->email_pesan_terakhir }}</div>@endif
                            @else
                                <span class="text-muted">Belum relevan{{ $fms->emailMenyala ? '' : ' (pengiriman email belum dinyalakan)' }}</span>
                            @endif
                        </dd>

                        @if ($o->alasan)
                            <dt class="col-sm-4 col-lg-3">Alasan</dt>
                            <dd class="col-sm-8 col-lg-9" data-fms-alasan>
                                <code>{{ $o->alasan }}</code>
                                <div class="mt-1 text-break">{{ $b->penjelasan }}</div>
                                @if ($b->perbaikan)
                                    <div class="small text-muted mt-1">Diperbaiki oleh: {{ \App\Services\Fms\FmsTampilan::siapaMemperbaiki($b->perbaikan) }}</div>
                                @endif
                            </dd>
                        @endif

                        @if ($o->pesan_terakhir && $o->pesan_terakhir !== $b->penjelasan && $o->status_sinkron !== \App\Models\FmsOutbox::SENT)
                            <dt class="col-sm-4 col-lg-3">Pesan terakhir</dt>
                            <dd class="col-sm-8 col-lg-9 text-break">{{ $o->pesan_terakhir }}</dd>
                        @endif

                        <dt class="col-sm-4 col-lg-3">X-Request-Id</dt>
                        <dd class="col-sm-8 col-lg-9" data-fms-request-id><span class="font-monospace text-break">{{ $o->fms_request_id ?: '-' }}</span>
                            @if ($o->fms_request_id)<span class="small text-muted ms-1">(sebutkan saat melapor ke tim FMS)</span>@endif
                        </dd>

                        <dt class="col-sm-4 col-lg-3">Percobaan</dt>
                        <dd class="col-sm-8 col-lg-9">
                            {{ $o->percobaan }} kali kirim ke FMS, kunci <span class="font-monospace text-break">{{ $o->idempotency_key }}</span>
                            @if ($o->next_attempt_at && in_array($o->status_sinkron, [\App\Models\FmsOutbox::PENDING, \App\Models\FmsOutbox::FAILED_RETRYABLE], true))
                                <div class="small text-muted">Percobaan berikutnya sekitar {{ $waktu($o->next_attempt_at) }} WIB</div>
                            @endif
                        </dd>

                        @if ($o->catatan_penanganan)
                            <dt class="col-sm-4 col-lg-3">Catatan penanganan</dt>
                            <dd class="col-sm-8 col-lg-9 text-break" data-fms-catatan>{{ $o->catatan_penanganan }}</dd>
                        @endif
                    </dl>

                    @foreach ($b->peringatan as $peringatan)
                        <div class="alert alert-warning py-2 mb-2" role="alert" data-fms-peringatan>
                            <i class="bi bi-exclamation-triangle me-1"></i> {{ $peringatan }}
                        </div>
                    @endforeach

                    @if ($b->adaAksi())
                        @include('admin.fms.partials.aksi', [
                            'id' => $o->id,
                            'boleh' => $b->boleh,
                            'disarankanBangunUlang' => $b->disarankanBangunUlang,
                            'adaPayload' => $b->adaPayload,
                            'emailSudahTerkirim' => $o->email_sent_at !== null,
                            'kembali' => 'detail',
                        ])
                    @elseif (! $b->boleh['kirim_ulang'] && ! $b->boleh['bangun_ulang'] && ! $b->boleh['email_ulang'] && in_array($o->status_sinkron, [\App\Models\FmsOutbox::NEEDS_ADMIN, \App\Models\FmsOutbox::IGNORED, \App\Models\FmsOutbox::FAILED_RETRYABLE], true))
                        <p class="small text-muted mb-0">Tombol kirim ulang tidak tersedia: peran Anda tidak memilikinya, atau integrasi FMS sedang dimatikan atau belum lengkap.</p>
                    @endif

                    @if ($b->riwayat !== [])
                        <details class="mt-3" @if (in_array($o->status_sinkron, [\App\Models\FmsOutbox::NEEDS_ADMIN, \App\Models\FmsOutbox::FAILED_RETRYABLE], true)) open @endif>
                            <summary class="small fw-semibold">Riwayat percobaan ({{ count($b->riwayat) }} terbaru)</summary>
                            <div class="table-responsive mt-2">
                                <table class="table table-sm align-middle mb-0" data-fms-riwayat>
                                    <thead>
                                        <tr>
                                            <th class="text-nowrap">Waktu</th>
                                            <th>Jenis</th>
                                            <th>HTTP</th>
                                            <th>Kode</th>
                                            <th>Ringkasan</th>
                                            <th>X-Request-Id</th>
                                            <th>Oleh</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($b->riwayat as $r)
                                            <tr>
                                                <td class="text-nowrap small">{{ $waktu($r['waktu']) ?? '-' }}</td>
                                                <td class="small">{{ $r['tipe'] }}</td>
                                                <td class="small">{{ $r['http'] ?: '-' }}</td>
                                                <td class="small text-break">{{ $r['reason'] ?: ($r['kode'] ?: '-') }}</td>
                                                <td class="small text-break">{{ $r['ringkasan'] ?: '-' }}</td>
                                                <td class="small font-monospace text-break">{{ $r['request_id'] ?: '-' }}</td>
                                                <td class="small text-break">{{ $r['oleh'] ?? 'Sistem' }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    @endif
                </div>
            @empty
                <p class="text-muted mb-0" data-fms-kosong>
                    Belum ada pembayaran Midtrans pesanan ini yang dilaporkan ke FMS. Pesanan gratis, pendaftar manual, dan pembayaran sebelum tanggal go-live tidak dilaporkan.
                </p>
            @endforelse
        </div>
    </div>
@endif
