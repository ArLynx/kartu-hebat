@extends('layouts.portal')

@section('title', 'Monitoring LPJ & Blokir NIK')
@section('header', 'Monitoring LPJ & Blokir NIK')

@section('content')
<div class="space-y-6">

    {{-- HEADER & DESKRIPSI --}}
    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <p class="section-kicker">Admin Kabupaten</p>
            <h1 class="mt-1 text-2xl font-extrabold text-navy-950 sm:text-3xl">
                Monitoring LPJ & Blokir NIK
            </h1>
            <p class="mt-1.5 text-sm text-slate-600">
                Pantau pengumpulan Laporan Pertanggungjawaban penerima beasiswa dan kelola status blokir NIK untuk pendaftaran periode berikutnya.
            </p>
        </div>
    </div>

    {{-- PILIHAN TAHUN / PERIODE BEASISWA --}}
    <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div class="flex items-center gap-3">
            <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-brand-50 text-brand-700">
                <x-icon name="calendar" class="h-5 w-5" />
            </div>
            <div>
                <h2 class="text-sm font-bold text-navy-950">Tahun / Periode Beasiswa</h2>
                <p class="text-xs text-slate-500">Pilih tahun periode untuk melihat monitoring LPJ dan kewajiban penerima.</p>
            </div>
        </div>
        @if($periodes->isNotEmpty())
            <form method="GET" action="{{ route('operator.lpj.index') }}" class="flex items-center gap-2">
                @if($selectedType)
                    <input type="hidden" name="application_type" value="{{ $selectedType }}">
                @endif
                @if(request('status_lpj'))
                    <input type="hidden" name="status_lpj" value="{{ request('status_lpj') }}">
                @endif
                @if(request('status_blacklist'))
                    <input type="hidden" name="status_blacklist" value="{{ request('status_blacklist') }}">
                @endif
                @if(request('q'))
                    <input type="hidden" name="q" value="{{ request('q') }}">
                @endif
                <select name="periode_id" class="form-input text-sm font-semibold !py-2 sm:min-w-[260px]" onchange="this.form.submit()">
                    @foreach($periodes as $p)
                        <option value="{{ $p->id }}" @selected($selectedPeriodeId === $p->id)>
                            Periode {{ $p->nama ?: $p->tahun }}@if($p->status === 'aktif') (Aktif)@endif
                        </option>
                    @endforeach
                </select>
            </form>
        @endif
    </div>

    {{-- PILIHAN JENIS / JALUR BEASISWA (PERSIS SEPERTI DI HALAMAN PENETAPAN) --}}
    <div>
        <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between mb-3">
            <div>
                <span class="text-xs font-bold uppercase tracking-wider text-slate-500">Pilih Jenis / Jalur Beasiswa:</span>
                <p class="text-xs text-slate-500">Pilih salah satu kartu di bawah untuk menyaring data penerima LPJ, atau klik Semua Jalur.</p>
            </div>
            <div>
                <a href="{{ route('operator.lpj.index', array_merge(request()->except('application_type', 'page'))) }}"
                   class="inline-flex items-center gap-2 rounded-xl px-3.5 py-2 text-xs font-bold transition {{ empty($selectedType) ? 'bg-navy-900 text-white shadow-sm ring-2 ring-navy-900/20' : 'bg-slate-100 text-slate-700 hover:bg-slate-200' }}">
                    <span>Semua Jalur</span>
                    <span class="rounded-full px-2 py-0.5 text-[11px] {{ empty($selectedType) ? 'bg-white/20 text-white' : 'bg-slate-200 text-slate-700' }}">
                        {{ number_format($totalPenerimaSemuaJalur) }}
                    </span>
                </a>
            </div>
        </div>

        <div class="grid gap-3 sm:grid-cols-2">
            @foreach($applicationTypes as $type)
                @php
                    $isActive = ($selectedType === $type->value);
                    $count = $typeCounts[$type->value] ?? 0;
                    $sudah = $typeSudahLpjCounts[$type->value] ?? 0;
                @endphp
                <a href="{{ route('operator.lpj.index', array_merge(request()->except('page'), ['application_type' => $isActive ? null : $type->value])) }}"
                   class="rounded-xl border p-5 transition {{ $isActive ? 'border-brand-500 bg-brand-50 ring-2 ring-brand-100 shadow-sm' : 'border-slate-200 bg-white hover:border-brand-200' }}">
                    <div class="flex items-center justify-between gap-4">
                        <div>
                            <p class="font-display text-lg font-bold text-navy-900">Jalur {{ $type->label() }}</p>
                            <p class="mt-1 text-sm text-slate-500">{{ $type->description() }}</p>
                            <p class="mt-2 text-xs font-semibold {{ $sudah === $count && $count > 0 ? 'text-emerald-700' : 'text-slate-600' }}">
                                Progress LPJ: <span class="font-bold text-navy-950">{{ $sudah }}</span> dari <span class="font-bold text-navy-950">{{ $count }}</span> Mahasiswa Terkumpul
                            </p>
                        </div>
                        <span class="inline-flex min-w-10 items-center justify-center rounded-full px-3 py-1 text-sm font-bold {{ $isActive ? 'bg-brand-600 text-white' : 'bg-navy-900 text-white' }}">
                            {{ number_format($count) }}
                        </span>
                    </div>
                </a>
            @endforeach
        </div>
    </div>

    {{-- STATS CARDS --}}
    <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
        <div class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
            <p class="text-xs font-medium text-slate-500">
                Total Penerima {{ $selectedTypeEnum ? 'Jalur ' . $selectedTypeEnum->label() : '' }}
            </p>
            <p class="mt-1 text-2xl font-extrabold text-navy-950">{{ number_format($totalPenerima) }}</p>
            <p class="mt-1 text-[11px] text-slate-500">Periode {{ $selectedPeriode?->nama ?: ($selectedPeriode?->tahun ?? '-') }}</p>
        </div>

        <div class="rounded-xl border border-emerald-200 bg-emerald-50/50 p-4 shadow-sm">
            <p class="text-xs font-medium text-emerald-700">Sudah Upload LPJ</p>
            <p class="mt-1 text-2xl font-extrabold text-emerald-800">{{ number_format($totalSudahLpj) }}</p>
            <p class="mt-1 text-[11px] text-emerald-700">
                {{ $totalPenerima > 0 ? round(($totalSudahLpj / $totalPenerima) * 100, 1) : 0 }}% terkumpul ·
                <span class="font-semibold">{{ number_format($totalDisetujui) }}</span> disetujui ·
                <span class="font-semibold">{{ number_format($totalMenungguVerifikasi) }}</span> menunggu verifikasi
            </p>
        </div>

        <div class="rounded-xl border border-amber-200 bg-amber-50/50 p-4 shadow-sm">
            <p class="text-xs font-medium text-amber-700">Belum Kumpul LPJ</p>
            <p class="mt-1 text-2xl font-extrabold text-amber-800">{{ number_format($totalBelumLpj) }}</p>
            <p class="mt-1 text-[11px] text-amber-600">Kewajiban tersisa</p>
        </div>

        <div class="rounded-xl border border-amber-200 bg-amber-50/50 p-4 shadow-sm">
            <p class="text-xs font-medium text-amber-700">Perlu Penyelesaian LPJ</p>
            <p class="mt-1 text-2xl font-extrabold text-amber-800">{{ number_format($totalDiblokir) }}</p>
            <p class="mt-1 text-[11px] text-amber-600">Pendaftaran baru ditangguhkan</p>
        </div>
    </div>

    {{-- FILTER BAR --}}
    <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <form method="GET" action="{{ route('operator.lpj.index') }}" class="grid gap-4 md:grid-cols-3">
            @if($selectedPeriodeId)
                <input type="hidden" name="periode_id" value="{{ $selectedPeriodeId }}">
            @endif
            @if($selectedType)
                <input type="hidden" name="application_type" value="{{ $selectedType }}">
            @endif

            {{-- Filter Status LPJ --}}
            <div>
                <label for="status_lpj" class="form-label text-xs">Status Berkas LPJ</label>
                <select id="status_lpj" name="status_lpj" class="form-input text-sm" onchange="this.form.submit()">
                    <option value="">Semua Status LPJ</option>
                    <option value="belum_upload" @selected(request('status_lpj') === 'belum_upload')>Belum Upload</option>
                    <option value="menunggu_verifikasi" @selected(request('status_lpj') === 'menunggu_verifikasi')>Menunggu Verifikasi</option>
                    <option value="disetujui" @selected(request('status_lpj') === 'disetujui')>Disetujui</option>
                    <option value="ditolak" @selected(request('status_lpj') === 'ditolak')>Perlu Perbaikan (Ditolak)</option>
                </select>
            </div>

            {{-- Filter Status Kewajiban --}}
            <div>
                <label for="status_blacklist" class="form-label text-xs">Status Kewajiban LPJ</label>
                <select id="status_blacklist" name="status_blacklist" class="form-input text-sm" onchange="this.form.submit()">
                    <option value="">Semua Status Kewajiban</option>
                    <option value="belum_upload" @selected(request('status_blacklist') === 'belum_upload')>Belum Upload LPJ</option>
                    <option value="menunggu_verifikasi" @selected(request('status_blacklist') === 'menunggu_verifikasi')>Menunggu Verifikasi</option>
                    <option value="selesai" @selected(request('status_blacklist') === 'selesai')>Selesai</option>
                    <option value="perlu_penyelesaian" @selected(in_array(request('status_blacklist'), ['perlu_penyelesaian', 'diblokir'], true))>Perlu Penyelesaian (Diblokir)</option>
                </select>
            </div>

            {{-- Pencarian --}}
            <div>
                <label for="q" class="form-label text-xs">Cari Mahasiswa</label>
                <div class="flex gap-2">
                    <input id="q" name="q" type="text" class="form-input text-sm" placeholder="Nama / NIK / No. Daftar" value="{{ request('q') }}">
                    <button type="submit" class="btn-primary shrink-0 px-3">
                        <x-icon name="search" class="h-4 w-4" />
                    </button>
                    @if(request()->hasAny(['q', 'status_lpj', 'status_blacklist']))
                        <a href="{{ route('operator.lpj.index', array_filter(['periode_id' => $selectedPeriodeId, 'application_type' => $selectedType])) }}" class="btn-secondary shrink-0 px-3" title="Reset filter pencarian">
                            ✕
                        </a>
                    @endif
                </div>
            </div>
        </form>

        {{-- INFO JADWAL LPJ & PENJELASAN STATUS --}}
        <div class="mt-4 space-y-2 border-t border-slate-100 pt-3 text-xs text-slate-500">
            @if($selectedPeriode)
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-medium text-slate-700">Jadwal LPJ Periode Ini:</span>
                    @if($selectedPeriode->tanggal_mulai_lpj && $selectedPeriode->tanggal_selesai_lpj)
                        <span class="rounded bg-slate-100 px-2 py-0.5 font-semibold text-slate-800">
                            {{ $selectedPeriode->tanggal_mulai_lpj->format('d M Y') }} s/d {{ $selectedPeriode->tanggal_selesai_lpj->format('d M Y') }}
                        </span>
                        @if($selectedPeriode->isLpjOpen())
                            <span class="text-emerald-600 font-semibold">● Sedang Dibuka</span>
                        @elseif($selectedPeriode->isLpjPastDeadline())
                            <span class="text-rose-600 font-semibold">● Telah Lewat Batas Waktu</span>
                        @else
                            <span class="text-amber-600 font-semibold">● Belum Dimulai</span>
                        @endif
                    @else
                        <span class="italic text-slate-400">Jadwal LPJ belum diatur oleh Superadmin.</span>
                    @endif
                </div>
            @endif
            <p class="leading-relaxed text-slate-500">
                <span class="font-semibold text-slate-700">Keterangan:</span>
                <b>Status LPJ</b> menunjukkan kondisi berkas kuitansi mahasiswa, sedangkan <b>Kewajiban LPJ</b> menunjukkan status penangguhan/blokir NIK untuk periode berikutnya. Memilih <b>Disetujui (Selesai)</b> akan menyetujui LPJ dan membuka blokir NIK; memilih <b>Ditolak (Blokir NIK)</b> akan meminta perbaikan berkas sekaligus menangguhkan NIK hingga LPJ disetujui.
            </p>
        </div>
    </div>

    {{-- TABEL DATA --}}
    <section class="table-shell">
        <div class="overflow-x-auto">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Mahasiswa</th>
                        <th>Perguruan Tinggi</th>
                        <th>Kategori</th>
                        <th>UKT</th>
                        <th>Status LPJ</th>
                        <th>Kewajiban LPJ</th>
                        <th>Keputusan</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($pendaftarans as $pendaftaran)
                        @php
                            $lpj = $pendaftaran->laporanPertanggungjawaban;
                            $activeBlacklist = $pendaftaran->blacklists->firstWhere('aktif', true);
                            $nik = $pendaftaran->dataPribadi?->nik;
                            $nama = $pendaftaran->dataPribadi?->nama_lengkap ?? $pendaftaran->user?->name;
                        @endphp
                        <tr>
                            {{-- MAHASISWA --}}
                            <td>
                                <p class="font-bold text-slate-900">{{ $nama }}</p>
                                <div class="mt-1 flex flex-wrap items-center gap-2 text-xs text-slate-500">
                                    <span class="font-mono bg-slate-100 px-1.5 py-0.5 rounded text-slate-700">NIK: {{ $nik ?? '-' }}</span>
                                    <span>{{ $pendaftaran->nomor_pendaftaran }}</span>
                                    <span class="rounded bg-slate-100 px-1.5 py-0.5 font-medium text-slate-600">Thn {{ $pendaftaran->periode?->tahun }}</span>
                                </div>
                            </td>

                            {{-- PENDIDIKAN --}}
                            <td>
                                <p class="text-sm font-semibold text-slate-800">
                                    {{ $pendaftaran->pendidikan?->universitas ?? '-' }}
                                </p>
                                @if($pendaftaran->pendidikan?->fakultas)
                                    <p class="text-xs text-slate-600">
                                        {{ $pendaftaran->pendidikan->fakultas }}
                                    </p>
                                @endif
                                <p class="text-xs text-slate-500">
                                    {{ $pendaftaran->pendidikan?->program_studi ?? '-' }} ({{ $pendaftaran->pendidikan?->jenjang ?? '-' }} Sem {{ $pendaftaran->pendidikan?->semester ?? '-' }})
                                </p>
                            </td>

                            {{-- KATEGORI --}}
                            <td>
                                <p class="text-sm font-semibold text-slate-800">
                                    {{ $pendaftaran->kategoriBeasiswa?->nama ?? 'Beasiswa' }}
                                </p>
                                <p class="mt-0.5 text-xs text-slate-500">
                                    {{ $pendaftaran->jalurBeasiswa?->nama ?? '-' }}
                                </p>
                            </td>

                            {{-- UKT --}}
                            <td>
                                @php
                                    $nominalUkt = $pendaftaran->pendidikan?->nominal_ukt;
                                @endphp
                                <p class="whitespace-nowrap font-semibold text-slate-900">
                                    {{ $nominalUkt !== null ? 'Rp '.number_format((float) $nominalUkt, 0, ',', '.') : '-' }}
                                </p>
                            </td>

                            {{-- STATUS LPJ --}}
                            <td>
                                @if(! $lpj || $lpj->status === 'belum_upload')
                                    <span class="status-chip status-warning text-xs">Belum Upload</span>
                                @elseif($lpj->status === 'menunggu_verifikasi')
                                    <span class="status-chip status-purple text-xs">Menunggu Verifikasi</span>
                                @elseif($lpj->status === 'disetujui')
                                    <span class="status-chip status-success text-xs">Disetujui</span>
                                @elseif($lpj->status === 'ditolak')
                                    <span class="status-chip status-danger text-xs">Perlu Perbaikan (Ditolak)</span>
                                @endif

                                @if($lpj && $lpj->file_path)
                                    <div class="mt-1.5">
                                        <a href="{{ route('operator.lpj.file', $pendaftaran) }}" target="_blank" class="inline-flex items-center gap-1 text-xs font-semibold text-brand-700 hover:underline">
                                            <x-icon name="document" class="h-3.5 w-3.5" />
                                            Lihat Berkas LPJ
                                        </a>
                                        @if($lpj->uploaded_at)
                                            <p class="text-[10px] text-slate-400">
                                                Upload: {{ $lpj->uploaded_at->format('d/m/Y H:i') }}
                                            </p>
                                        @endif
                                    </div>
                                @endif
                            </td>

                            {{-- STATUS KEWAJIBAN LPJ --}}
                            <td>
                                @if($activeBlacklist)
                                    <span class="status-chip status-danger gap-1 text-xs">
                                        <x-icon name="information-circle" class="h-3.5 w-3.5" />
                                        Perlu Penyelesaian (Diblokir)
                                    </span>
                                    <p class="mt-1 max-w-[220px] text-[11px] leading-relaxed text-slate-600 break-words whitespace-normal" title="{{ $activeBlacklist->alasan }}">
                                        {{ $activeBlacklist->alasan }}
                                    </p>
                                @elseif($lpj && $lpj->status === 'disetujui')
                                    <span class="status-chip status-success gap-1 text-xs">
                                        <x-icon name="check" class="h-3.5 w-3.5" />
                                        Selesai
                                    </span>
                                    <p class="mt-1 text-[11px] text-slate-400">LPJ telah disetujui</p>
                                @elseif($lpj && $lpj->status === 'menunggu_verifikasi')
                                    <span class="status-chip status-purple text-xs">
                                        Menunggu Verifikasi
                                    </span>
                                    <p class="mt-1 text-[11px] text-slate-500">Berkas masuk, menunggu pemeriksaan</p>
                                @elseif($lpj && $lpj->status === 'ditolak')
                                    <span class="status-chip status-danger text-xs">
                                        Perlu Perbaikan (Ditolak)
                                    </span>
                                    <p class="mt-1 text-[11px] text-slate-500">Menunggu unggah ulang mahasiswa</p>
                                @else
                                    <span class="status-chip status-warning text-xs">
                                        Belum Upload LPJ
                                    </span>
                                    <p class="mt-1 text-[11px] text-slate-400">Menunggu berkas dari mahasiswa</p>
                                @endif
                            </td>

                            {{-- KEPUTUSAN --}}
                            <td>
                                @php
                                    $isAccepted = ! $activeBlacklist && $lpj && $lpj->status === 'disetujui';
                                    $isRejected = (bool) $activeBlacklist || ($lpj && $lpj->status === 'ditolak');
                                    $selectedAction = $isAccepted ? 'unblock' : ($isRejected ? 'block' : '');
                                    $alasanValue = $activeBlacklist?->alasan ?? $lpj?->catatan;
                                @endphp
                                <form method="POST" action="{{ route('operator.lpj.blacklist', $pendaftaran) }}"
                                      class="flex min-w-[280px] flex-col gap-2"
                                      x-data="{ action: @js($selectedAction) }">
                                    @csrf
                                    <div class="flex items-center gap-2">
                                        <select name="action"
                                                x-model="action"
                                                :class="action === 'unblock'
                                                    ? '!border-emerald-500 !bg-emerald-50 !text-emerald-800'
                                                    : (action === 'block'
                                                        ? '!border-rose-500 !bg-rose-50 !text-rose-800'
                                                        : '!border-slate-300 text-slate-700')"
                                                class="form-input !w-44 !py-2 text-xs font-semibold rounded-lg transition-colors"
                                                required>
                                            <option value="">Pilih</option>
                                            <option value="unblock" @selected($isAccepted)>Disetujui (Selesai)</option>
                                            <option value="block" @selected($isRejected)>Ditolak (Blokir NIK)</option>
                                        </select>
                                        <button type="submit" class="btn-primary !px-3 !py-2 shrink-0" title="Simpan keputusan">
                                            <x-icon name="check" class="h-4 w-4" />
                                        </button>
                                    </div>
                                    <textarea name="alasan" rows="3" maxlength="500"
                                              x-bind:required="action === 'block'"
                                              class="form-input !py-2 text-xs"
                                              placeholder="Alasan penolakan — wajib diisi jika Ditolak">{{ $alasanValue }}</textarea>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="py-12 text-center text-slate-500">
                                Tidak ada data penerima beasiswa yang cocok dengan filter yang dipilih.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($pendaftarans->hasPages())
            <div class="border-t border-slate-200 px-5 py-4">
                {{ $pendaftarans->links() }}
            </div>
        @endif
    </section>

</div>
@endsection
