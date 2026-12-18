<?php

namespace App\Http\Controllers\Report;

use App\Http\Controllers\Controller;
use App\Models\Data\DataKaryawan;
use App\Models\DataMaster\Departemen;
use App\Models\DataMaster\KontrakKerja;
use App\Models\DataMaster\Perusahaan;
use App\Models\DataMaster\WilayahKerja;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Services\SiskaPresentation;

class RingkasanSiskaController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
        $this->middleware('check.access:ringkasan-siska')->only('index');
    }

    private function baseQuery(Request $request)
    {
        $q = DataKaryawan::query();

        if ($request->filter_status)     $q->where('sts_kry',    $request->filter_status);
        if ($request->filter_perusahaan) $q->where('perusahaan', $request->filter_perusahaan);
        if ($request->filter_kontrak)    $q->where('sts_ktr',     $request->filter_kontrak);

        if ($request->filter_wilker) {
            $q->where('wilker', $request->filter_wilker);
        }
        if ($request->filter_area) {
            $q->where('unit_krj', $request->filter_area);
        }
        if ($request->filter_departemen) {
            $depIds = Departemen::where('nama_dep', $request->filter_departemen)->pluck('id');
            $q->whereIn('departemen', $depIds);
        }

        if ($request->filter_tgl_masuk_dari) {
            $q->whereDate('tgl_masuk', '>=', $request->filter_tgl_masuk_dari);
        }
        if ($request->filter_tgl_masuk_sampai) {
            $q->whereDate('tgl_masuk', '<=', $request->filter_tgl_masuk_sampai);
        }
        if ($request->filter_tgl_phk_dari) {
            $q->whereDate('tgl_phk', '>=', $request->filter_tgl_phk_dari);
        }
        if ($request->filter_tgl_phk_sampai) {
            $q->whereDate('tgl_phk', '<=', $request->filter_tgl_phk_sampai);
        }

        // ── BARU: Exclude TOP MANAJEMENT jika checkbox tidak dicentang ──
        // Default: TIDAK dicentang = exclude (nilai '0' atau null)
        // Dicentang = include (nilai '1')
        if ($request->input('filter_include_top_mgmt', '0') !== '1') {
            $topMgmtIds = Departemen::where('nama_dep', 'TOP MANAJEMENT')->pluck('id');
            if ($topMgmtIds->isNotEmpty()) {
                $q->whereNotIn('departemen', $topMgmtIds);
            }
        }

        return $q;
    }

    // ================================================================
    // INDEX
    // ================================================================
    public function index(Request $request)
    {
        $base = $this->baseQuery($request);

        $totalKaryawan = (clone $base)->count();
        $statAktif     = (clone $base)->where('sts_kry', 'AKTIF')->count();
        $statNonAktif  = (clone $base)->where('sts_kry', 'NON-AKTIF')->count();
        $statCalon     = (clone $base)->where('sts_kry', 'CALON')->count();
        $statLakiLaki  = (clone $base)->where('sex', 'LAKI-LAKI')->count();
        $statPerempuan = (clone $base)->where('sex', 'PEREMPUAN')->count();

        // ---- Per PT ----
        $perPT = (clone $base)
            ->select('perusahaan', DB::raw('COUNT(*) as jumlah'))
            ->whereNotNull('perusahaan')
            ->groupBy('perusahaan')
            ->get()
            ->map(function ($r) {
                $p = Perusahaan::find($r->perusahaan);
                return [
                    'id'        => (int) $r->perusahaan,
                    'label'     => $p->nama_prs1 ?? 'Tidak Diketahui',
                    'singkatan' => $p->nama_prs2 ?? '-',
                    'bidang'    => $p->bidang_ush ?? '-',
                    'jumlah'    => (int) $r->jumlah,
                ];
            })
            ->sortByDesc('jumlah')
            ->values();

        // ---- Bidang Usaha ----
        $perBidangUsaha = $perPT
            ->groupBy('bidang')
            ->map(fn($g, $key) => ['label' => $key, 'jumlah' => $g->sum('jumlah')])
            ->values()
            ->sortByDesc('jumlah')
            ->values();

        // ---- Pusat & Cabang (per Wilayah Kerja) ----
        // wilker di karyawan = nama wilayah_krj langsung ("JAWA TIMUR")
        $perPusatCabang = (clone $base)
            ->select('wilker', DB::raw('COUNT(*) as jumlah'))
            ->whereNotNull('wilker')
            ->groupBy('wilker')
            ->get()
            ->map(fn($r) => [
                'id'     => $r->wilker,   // nama wilayah sebagai identifier
                'label'  => $r->wilker,
                'jumlah' => (int) $r->jumlah,
            ])
            ->sortByDesc('jumlah')
            ->values();

        // ---- Area Kerja (unit_krj = ID WilayahKerja) ----
        $perUnitKerja = (clone $base)
            ->select('unit_krj', DB::raw('COUNT(*) as jumlah'))
            ->whereNotNull('unit_krj')
            ->groupBy('unit_krj')
            ->get()
            ->map(function ($r) {
                $wk   = WilayahKerja::find($r->unit_krj);
                $area = $wk?->area_krj ?? 'Tidak Diketahui';
                $skt  = $wk?->singkatan_wk ? ' (' . $wk->singkatan_wk . ')' : '';
                return [
                    'id'      => (int) $r->unit_krj,
                    'label'   => $area . $skt,
                    'wilayah' => $wk?->wilayah_krj ?? '-',
                    'jumlah'  => (int) $r->jumlah,
                ];
            })
            ->sortByDesc('jumlah')
            ->values();

        // ---- Departemen ----
        $perDepartemen = (clone $base)
            ->select('departemen', DB::raw('COUNT(*) as jumlah'))
            ->whereNotNull('departemen')
            ->groupBy('departemen')
            ->get()
            ->map(function ($r) {
                $dep = Departemen::find($r->departemen);
                return [
                    'id'        => (int) $r->departemen,
                    'label'     => $dep->nama_dep ?? 'Tidak Diketahui',
                    'singkatan' => $dep->singkatan_dep ?? '-',
                    'jumlah'    => (int) $r->jumlah,
                ];
            })
            ->groupBy('label')
            ->map(fn($g) => [
                'id'        => $g->first()['id'],
                'label'     => $g->first()['label'],
                'singkatan' => $g->first()['singkatan'],
                'jumlah'    => $g->sum('jumlah'),
            ])
            ->values()
            ->sortByDesc('jumlah')
            ->values();

        // ---- Per Jabatan ----
        $perJabatan = (clone $base)
            ->select('departemen', DB::raw('COUNT(*) as jumlah'))
            ->whereNotNull('departemen')
            ->groupBy('departemen')
            ->get()
            ->map(function ($r) {
                $dep = Departemen::find($r->departemen);
                return [
                    'id'         => (int) $r->departemen,
                    'label'      => $dep->nama_jbt ?? 'Tidak Diketahui',
                    'singkatan'  => $dep->singkatan_jbt ?? '-',
                    'departemen' => $dep->nama_dep ?? '-',
                    'jumlah'     => (int) $r->jumlah,
                ];
            })
            ->sortByDesc('jumlah')
            ->values();

        // ---- Kontrak ----
        $perKontrak = (clone $base)
            ->select('sts_ktr', DB::raw('COUNT(*) as jumlah'))
            ->whereNotNull('sts_ktr')
            ->groupBy('sts_ktr')
            ->get()
            ->map(function ($r) {
                $ktr = KontrakKerja::find($r->sts_ktr);
                return [
                    'id'     => (int) $r->sts_ktr,
                    'label'  => $ktr->nama_ktr ?? 'Tidak Diketahui',
                    'kode'   => $ktr->singkatan_ktr ?? ($ktr->kode_ktr ?? '-'),
                    'jumlah' => (int) $r->jumlah,
                ];
            })
            ->sortByDesc('jumlah')
            ->values();

        // ================================================================
        // CROSS ANALYSIS: Departemen × Wilayah & Departemen × PT
        // ================================================================
        $filterDep        = $request->filter_departemen;
        $depWilayahMatrix = collect();
        $depPTMatrix      = collect();

        // Semua wilayah unik dalam hasil query — wilker = nama wilayah_krj langsung
        $allWilayah = (clone $base)
            ->select('wilker')->whereNotNull('wilker')
            ->distinct()->orderBy('wilker')
            ->pluck('wilker');

        // Semua PT unik
        $allPT = (clone $base)
            ->select('perusahaan')->whereNotNull('perusahaan')
            ->distinct()->pluck('perusahaan')
            ->map(fn($id) => [
                'id'        => $id,
                'singkatan' => Perusahaan::find($id)?->nama_prs2 ?? Perusahaan::find($id)?->nama_prs1 ?? '-',
                'nama'      => Perusahaan::find($id)?->nama_prs1 ?? '-',
            ])
            ->values();

        // Scope dep yang dimunculkan di matrix
        $depsForMatrix = $filterDep
            ? collect([$filterDep])
            : Departemen::select('nama_dep', DB::raw('MIN(CAST(kode_dep AS UNSIGNED)) as min_kode'))
            ->groupBy('nama_dep')
            ->orderByRaw('MIN(CAST(kode_dep AS UNSIGNED)) ASC')
            ->pluck('nama_dep')
            ->filter(fn($nama) => $perDepartemen->pluck('label')->contains($nama))
            ->values();

        // Matrix Dep × Wilayah
        foreach ($depsForMatrix as $depNama) {
            $depIds = Departemen::where('nama_dep', $depNama)->pluck('id');
            $row    = ['departemen' => $depNama, 'total' => 0, 'wilayah' => []];

            foreach ($allWilayah as $wNama) {
                // wilker = nama wilayah langsung, query langsung pakai where
                $cnt   = (clone $base)
                    ->whereIn('departemen', $depIds)
                    ->where('wilker', $wNama)
                    ->count();
                $row['wilayah'][$wNama] = (int) $cnt;
                $row['total'] += $cnt;
            }
            $depWilayahMatrix->push($row);
        }

        // Matrix Dep × PT
        foreach ($depsForMatrix as $depNama) {
            $depIds = Departemen::where('nama_dep', $depNama)->pluck('id');
            $row    = ['departemen' => $depNama, 'total' => 0, 'pt' => []];

            foreach ($allPT as $pt) {
                $cnt = (clone $base)
                    ->whereIn('departemen', $depIds)
                    ->where('perusahaan', $pt['id'])
                    ->count();
                $row['pt'][$pt['singkatan']] = [
                    'jumlah' => (int) $cnt,
                    'nama'   => $pt['nama'],
                    'id'     => $pt['id'],
                ];
                $row['total'] += $cnt;
            }
            $depPTMatrix->push($row);
        }

        // ---- Master data filter ----
        $perusahaans       = Perusahaan::orderBy('nama_prs1')->get();
        $kontrakOptions    = KontrakKerja::orderBy('kode_ktr')->get();
        $departemenOptions = Departemen::select(
            'nama_dep',
            'singkatan_dep',
            DB::raw('MIN(CAST(kode_dep AS UNSIGNED)) as min_kode')
        )
            ->groupBy('nama_dep', 'singkatan_dep')
            ->orderBy('min_kode')
            ->get();

        // Wilayah Kerja options (nama unik, bukan ID)
        $wilayahKerjaOptions = WilayahKerja::select('wilayah_krj')
            ->groupBy('wilayah_krj')
            ->orderBy('wilayah_krj')
            ->get();

        // Area Kerja options — tampilkan semua atau filter berdasarkan wilker terpilih
        $areaKerjaQuery = WilayahKerja::orderBy('area_krj');
        if ($request->filter_wilker) {
            $areaKerjaQuery->where('wilayah_krj', $request->filter_wilker);
        }
        $areaKerjaOptions = $areaKerjaQuery->get();

        $currentFilters = [
            'perusahaan'          => $request->filter_perusahaan,
            'wilker'              => $request->filter_wilker,
            'area'                => $request->filter_area,
            'status'              => $request->filter_status,
            'kontrak'             => $request->filter_kontrak,
            'departemen'          => $request->filter_departemen,
            'tgl_masuk_dari'      => $request->filter_tgl_masuk_dari,
            'tgl_masuk_sampai'    => $request->filter_tgl_masuk_sampai,
            'tgl_phk_dari'        => $request->filter_tgl_phk_dari,
            'tgl_phk_sampai'      => $request->filter_tgl_phk_sampai,
            // BARU
            'include_top_mgmt'    => $request->input('filter_include_top_mgmt', '0'),
        ];

        return view('reports.index', compact(
            'totalKaryawan',
            'statAktif',
            'statNonAktif',
            'statCalon',
            'statLakiLaki',
            'statPerempuan',
            'perPT',
            'perPusatCabang',
            'perUnitKerja',
            'perDepartemen',
            'perJabatan',
            'perBidangUsaha',
            'perKontrak',
            'depWilayahMatrix',
            'depPTMatrix',
            'allWilayah',
            'allPT',
            'depsForMatrix',
            'perusahaans',
            'kontrakOptions',
            'wilayahKerjaOptions',
            'areaKerjaOptions',
            'departemenOptions',
            'currentFilters'
        ));
    }

    // ================================================================
    // AJAX: Area kerja options untuk dropdown dinamis (filter wilker berubah)
    // ================================================================
    public function areaByWilker(Request $request)
    {
        $areas = WilayahKerja::when($request->wilker, fn($q) => $q->where('wilayah_krj', $request->wilker))
            ->orderBy('area_krj')
            ->get(['id', 'area_krj', 'singkatan_wk', 'wilayah_krj']);

        return response()->json($areas);
    }

    // ================================================================
    // AJAX: Detail karyawan drill-down
    // ================================================================
    public function detail(Request $request)
    {
        $type  = $request->type;
        $value = $request->value;

        $q = DataKaryawan::with([
            'perusahaanRelation',
            'departemenRelation',
            'wilayahKerjaRelation',
            'kontrakRelation',
            'unitKerjaRelation',
        ]);

        // Terapkan filter global
        if ($request->filter_status)     $q->where('sts_kry',    $request->filter_status);
        if ($request->filter_perusahaan) $q->where('perusahaan', $request->filter_perusahaan);
        if ($request->filter_kontrak)    $q->where('sts_ktr',     $request->filter_kontrak);

        // wilker = nama wilayah langsung; unit_krj = ID area kerja
        if ($request->filter_wilker) {
            $q->where('wilker', $request->filter_wilker);
        }
        if ($request->filter_area) {
            $q->where('unit_krj', $request->filter_area);
        }

        if ($request->filter_departemen) {
            $depIds = Departemen::where('nama_dep', $request->filter_departemen)->pluck('id');
            $q->whereIn('departemen', $depIds);
        }

        if ($request->filter_tgl_masuk_dari)   $q->whereDate('tgl_masuk', '>=', $request->filter_tgl_masuk_dari);
        if ($request->filter_tgl_masuk_sampai) $q->whereDate('tgl_masuk', '<=', $request->filter_tgl_masuk_sampai);
        if ($request->filter_tgl_phk_dari)     $q->whereDate('tgl_phk',   '>=', $request->filter_tgl_phk_dari);
        if ($request->filter_tgl_phk_sampai)   $q->whereDate('tgl_phk',   '<=', $request->filter_tgl_phk_sampai);

        // Terapkan filter drill-down
        switch ($type) {
            case 'pt':
                $q->where('perusahaan', $value);
                $title = 'Karyawan — ' . (Perusahaan::find($value)?->nama_prs1 ?? $value);
                break;
            case 'wilker':
                // value = nama wilayah_krj langsung
                $q->where('wilker', $value);
                $title = 'Karyawan — Wilayah: ' . $value;
                break;
            case 'unit_kerja':
                // value = ID WilayahKerja → filter unit_krj
                $q->where('unit_krj', $value);
                $wk    = WilayahKerja::find($value);
                $title = 'Karyawan — ' . ($wk?->area_krj ?? $value) . ($wk?->wilayah_krj ? ' (' . $wk->wilayah_krj . ')' : '');
                break;
            case 'departemen':
                $depIds = Departemen::where('nama_dep', $value)->pluck('id');
                $q->whereIn('departemen', $depIds);
                $title = 'Karyawan — Departemen: ' . $value;
                break;
            case 'jabatan':
                $q->where('departemen', $value);
                $title = 'Karyawan — Jabatan: ' . (Departemen::find($value)?->nama_jbt ?? $value);
                break;
            case 'bidang':
                $prsIds = Perusahaan::where('bidang_ush', $value)->pluck('id');
                $q->whereIn('perusahaan', $prsIds);
                $title = 'Karyawan — Bidang Usaha: ' . $value;
                break;
            case 'kontrak':
                $q->where('sts_ktr', $value);
                $title = 'Karyawan — Kontrak: ' . (KontrakKerja::find($value)?->nama_ktr ?? $value);
                break;
            case 'status':
                if ($value !== '') $q->where('sts_kry', $value);
                $title = $value ? 'Karyawan — Status: ' . $value : 'Semua Karyawan';
                break;
            case 'gender':
                $q->where('sex', $value);
                $title = 'Karyawan — ' . ($value === 'LAKI-LAKI' ? 'Laki-laki' : 'Perempuan');
                break;
            case 'dep_wilayah':
                [$depNama, $wNama] = explode('||', $value, 2);
                $depIds = Departemen::where('nama_dep', $depNama)->pluck('id');
                // wilker = nama wilayah langsung
                $q->whereIn('departemen', $depIds)->where('wilker', $wNama);
                $title = $depNama . ' — ' . $wNama;
                break;
            case 'dep_pt':
                [$depNama, $ptId] = explode('||', $value, 2);
                $depIds = Departemen::where('nama_dep', $depNama)->pluck('id');
                $q->whereIn('departemen', $depIds)->where('perusahaan', $ptId);
                $pt    = Perusahaan::find($ptId);
                $title = $depNama . ' — ' . ($pt?->nama_prs2 ?? $pt?->nama_prs1 ?? $ptId);
                break;
            default:
                $title = 'Detail Karyawan';
        }

        $karyawans = $q->orderBy('nama')->get()->map(function ($k) {
            $dep = Departemen::find($k->departemen);
            $uk  = WilayahKerja::find($k->unit_krj);   // unit_krj = ID area kerja
            return [
                'id'         => $k->id,
                'nrk'        => $k->nrk ?? '-',
                'nama'       => $k->nama,
                'sex'        => $k->sex ?? '-',
                'perusahaan' => $k->perusahaanRelation?->nama_prs2 ?? $k->perusahaanRelation?->nama_prs1 ?? '-',
                'departemen' => $dep?->nama_dep ?? '-',
                'jabatan'    => $dep?->nama_jbt ?? '-',
                'wilker'     => $k->wilker ?? '-',          // sudah nama wilayah langsung
                'unit_kerja' => $uk?->area_krj ?? '-',      // area kerja dari unit_krj ID
                'kontrak'    => $k->kontrakRelation?->singkatan_ktr ?? $k->kontrakRelation?->kode_ktr ?? '-',
                'sts_kry'    => $k->sts_kry ?? '-',
                'tgl_masuk'  => $k->tgl_masuk ? $k->tgl_masuk->format('d/m/Y') : '-',
            ];
        });

        return response()->json([
            'title' => $title,
            'total' => $karyawans->count(),
            'data'  => $karyawans,
        ]);
    }

    // ================================================================
    // AJAX: Breakdown jabatan dalam satu departemen
    // ================================================================
    public function jabatanByDepartemen(Request $request, $namaDep)
    {
        $base   = $this->baseQuery($request);
        $depIds = Departemen::where('nama_dep', $namaDep)->pluck('id');

        $rows = (clone $base)
            ->whereIn('departemen', $depIds)
            ->select('departemen', DB::raw('COUNT(*) as jumlah'))
            ->groupBy('departemen')
            ->get()
            ->map(function ($r) {
                $dep = Departemen::find($r->departemen);
                return [
                    'id'        => (int) $r->departemen,
                    'jabatan'   => $dep?->nama_jbt ?? '-',
                    'singkatan' => $dep?->singkatan_jbt ?? '-',
                    'jumlah'    => (int) $r->jumlah,
                ];
            })
            ->sortByDesc('jumlah')
            ->values();

        return response()->json([
            'departemen' => $namaDep,
            'data'       => $rows,
        ]);
    }

    public function exportPpt(Request $request)
    {
        // Section yang dipilih user
        $sections = $request->input('sections', []);
        if (empty($sections)) {
            return back()->with('error', 'Pilih minimal satu section untuk diekspor.');
        }

        // Re-run query sama seperti index() untuk ambil data
        $base = $this->baseQuery($request);

        $totalKaryawan = (clone $base)->count();
        $statAktif     = (clone $base)->where('sts_kry', 'AKTIF')->count();
        $statNonAktif  = (clone $base)->where('sts_kry', 'NON-AKTIF')->count();
        $statCalon     = (clone $base)->where('sts_kry', 'CALON')->count();
        $statLakiLaki  = (clone $base)->where('sex', 'LAKI-LAKI')->count();
        $statPerempuan = (clone $base)->where('sex', 'PEREMPUAN')->count();

        // Per PT
        $perPT = (clone $base)
            ->select('perusahaan', DB::raw('COUNT(*) as jumlah'))
            ->whereNotNull('perusahaan')
            ->groupBy('perusahaan')
            ->get()
            ->map(function ($r) {
                $p = Perusahaan::find($r->perusahaan);
                return [
                    'id'        => (int) $r->perusahaan,
                    'label'     => $p->nama_prs1 ?? 'Tidak Diketahui',
                    'singkatan' => $p->nama_prs2 ?? '-',
                    'bidang'    => $p->bidang_ush ?? '-',
                    'jumlah'    => (int) $r->jumlah,
                ];
            })->sortByDesc('jumlah')->values();

        $perBidangUsaha = $perPT
            ->groupBy('bidang')
            ->map(fn($g, $key) => ['label' => $key, 'jumlah' => $g->sum('jumlah')])
            ->values()->sortByDesc('jumlah')->values();

        $perPusatCabang = (clone $base)
            ->select('wilker', DB::raw('COUNT(*) as jumlah'))
            ->whereNotNull('wilker')
            ->groupBy('wilker')
            ->get()
            ->map(fn($r) => ['id' => $r->wilker, 'label' => $r->wilker, 'jumlah' => (int) $r->jumlah])
            ->sortByDesc('jumlah')->values();

        $perUnitKerja = (clone $base)
            ->select('unit_krj', DB::raw('COUNT(*) as jumlah'))
            ->whereNotNull('unit_krj')
            ->groupBy('unit_krj')
            ->get()
            ->map(function ($r) {
                $wk  = WilayahKerja::find($r->unit_krj);
                $skt = $wk?->singkatan_wk ? ' (' . $wk->singkatan_wk . ')' : '';
                return [
                    'id'      => (int) $r->unit_krj,
                    'label'   => ($wk?->area_krj ?? 'Tidak Diketahui') . $skt,
                    'wilayah' => $wk?->wilayah_krj ?? '-',
                    'jumlah'  => (int) $r->jumlah,
                ];
            })->sortByDesc('jumlah')->values();

        $perDepartemen = (clone $base)
            ->select('departemen', DB::raw('COUNT(*) as jumlah'))
            ->whereNotNull('departemen')
            ->groupBy('departemen')
            ->get()
            ->map(function ($r) {
                $dep = Departemen::find($r->departemen);
                return [
                    'id'        => (int) $r->departemen,
                    'label'     => $dep->nama_dep ?? 'Tidak Diketahui',
                    'singkatan' => $dep->singkatan_dep ?? '-',
                    'jumlah'    => (int) $r->jumlah,
                ];
            })
            ->groupBy('label')
            ->map(fn($g) => [
                'id'        => $g->first()['id'],
                'label'     => $g->first()['label'],
                'singkatan' => $g->first()['singkatan'],
                'jumlah'    => $g->sum('jumlah'),
            ])->values()->sortByDesc('jumlah')->values();

        $perJabatan = (clone $base)
            ->select('departemen', DB::raw('COUNT(*) as jumlah'))
            ->whereNotNull('departemen')
            ->groupBy('departemen')
            ->get()
            ->map(function ($r) {
                $dep = Departemen::find($r->departemen);
                return [
                    'id'         => (int) $r->departemen,
                    'label'      => $dep->nama_jbt ?? 'Tidak Diketahui',
                    'singkatan'  => $dep->singkatan_jbt ?? '-',
                    'departemen' => $dep->nama_dep ?? '-',
                    'jumlah'     => (int) $r->jumlah,
                ];
            })->sortByDesc('jumlah')->values();

        $perKontrak = (clone $base)
            ->select('sts_ktr', DB::raw('COUNT(*) as jumlah'))
            ->whereNotNull('sts_ktr')
            ->groupBy('sts_ktr')
            ->get()
            ->map(function ($r) {
                $ktr = KontrakKerja::find($r->sts_ktr);
                return [
                    'id'     => (int) $r->sts_ktr,
                    'label'  => $ktr->nama_ktr ?? 'Tidak Diketahui',
                    'kode'   => $ktr->singkatan_ktr ?? ($ktr->kode_ktr ?? '-'),
                    'jumlah' => (int) $r->jumlah,
                ];
            })->sortByDesc('jumlah')->values();

        // Matrix
        $allWilayah = (clone $base)
            ->select('wilker')->whereNotNull('wilker')
            ->distinct()->orderBy('wilker')->pluck('wilker');

        $allPT = (clone $base)
            ->select('perusahaan')->whereNotNull('perusahaan')
            ->distinct()->pluck('perusahaan')
            ->map(fn($id) => [
                'id'        => $id,
                'singkatan' => Perusahaan::find($id)?->nama_prs2 ?? Perusahaan::find($id)?->nama_prs1 ?? '-',
                'nama'      => Perusahaan::find($id)?->nama_prs1 ?? '-',
            ])->values();

        $depNames = $perDepartemen->pluck('label');
        $depWilayahMatrix = collect();
        $depPTMatrix      = collect();

        foreach ($depNames as $depNama) {
            $depIds = Departemen::where('nama_dep', $depNama)->pluck('id');

            // Matrix Wilayah
            $rowW = ['departemen' => $depNama, 'total' => 0, 'wilayah' => []];
            foreach ($allWilayah as $wNama) {
                $cnt = (clone $base)->whereIn('departemen', $depIds)->where('wilker', $wNama)->count();
                $rowW['wilayah'][$wNama] = (int) $cnt;
                $rowW['total'] += $cnt;
            }
            $depWilayahMatrix->push($rowW);

            // Matrix PT
            $rowP = ['departemen' => $depNama, 'total' => 0, 'pt' => []];
            foreach ($allPT as $pt) {
                $cnt = (clone $base)->whereIn('departemen', $depIds)->where('perusahaan', $pt['id'])->count();
                $rowP['pt'][$pt['singkatan']] = ['jumlah' => (int) $cnt, 'id' => $pt['id']];
                $rowP['total'] += $cnt;
            }
            $depPTMatrix->push($rowP);
        }

        // Label filter untuk tampil di cover slide
        $perusahaanLabel = null;
        if ($request->filter_perusahaan) {
            $prs = Perusahaan::find($request->filter_perusahaan);
            $perusahaanLabel = $prs?->nama_prs2 ?? $prs?->nama_prs1;
        }
        $areaLabel = null;
        if ($request->filter_area) {
            $wk = WilayahKerja::find($request->filter_area);
            $areaLabel = $wk?->area_krj;
        }
        $kontrakLabel = null;
        if ($request->filter_kontrak) {
            $ktr = KontrakKerja::find($request->filter_kontrak);
            $kontrakLabel = $ktr?->singkatan_ktr ?? $ktr?->nama_ktr;
        }

        // Bangun data array
        $data = [
            'totalKaryawan'    => $totalKaryawan,
            'statAktif'        => $statAktif,
            'statNonAktif'     => $statNonAktif,
            'statCalon'        => $statCalon,
            'statLakiLaki'     => $statLakiLaki,
            'statPerempuan'    => $statPerempuan,
            'perPT'            => $perPT,
            'perBidangUsaha'   => $perBidangUsaha,
            'perPusatCabang'   => $perPusatCabang,
            'perUnitKerja'     => $perUnitKerja,
            'perDepartemen'    => $perDepartemen,
            'perJabatan'       => $perJabatan,
            'perKontrak'       => $perKontrak,
            'depWilayahMatrix' => $depWilayahMatrix,
            'depPTMatrix'      => $depPTMatrix,
            'allWilayah'       => $allWilayah,
            'allPT'            => $allPT,
        ];

        $filters = [
            'perusahaan_label' => $perusahaanLabel,
            'wilker'           => $request->filter_wilker,
            'area_label'       => $areaLabel,
            'status'           => $request->filter_status,
            'kontrak_label'    => $kontrakLabel,
            'departemen'       => $request->filter_departemen,
            'tgl_masuk_dari'   => $request->filter_tgl_masuk_dari,
            'tgl_masuk_sampai' => $request->filter_tgl_masuk_sampai,
            'tgl_phk_dari'     => $request->filter_tgl_phk_dari,
            'tgl_phk_sampai'   => $request->filter_tgl_phk_sampai,
        ];

        // Generate PPT
        $service = new SiskaPresentation($data, $sections, $filters);
        $tmpPath = $service->build();

        $filename = 'SISKA_' . now()->format('Ymd_His') . '.pptx';

        return response()->download($tmpPath, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        ])->deleteFileAfterSend(true);
    }
}
