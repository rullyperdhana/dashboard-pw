<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GajiPppk;
use App\Models\PayrollPosting;
use App\Exports\GajiPppkExport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use App\Traits\CacheClearer;

class GajiPppkController extends Controller
{
    use CacheClearer;
    public function index(Request $request)
    {
        $query = GajiPppk::query();

        // Filter by period
        if ($request->has('bulan') && $request->has('tahun')) {
            $query->where('bulan', $request->bulan)->where('tahun', $request->tahun);
        } elseif ($request->has('tahun')) {
            $query->where('tahun', $request->tahun);
        }

        // Filter by SKPD
        if ($request->has('kdskpd')) {
            $query->where('gaji_pppk.kdskpd', $request->kdskpd);
        }

        $skpdMode = $request->input('skpd_mode', 'induk');
        $skpdDisplayExpr = $skpdMode === 'baru'
            ? 'COALESCE(s2.nmskpd, s1.nmsatker, sm.source_name, sm.nama_skpd, gaji_pppk.satker, gaji_pppk.skpd)'
            : 'COALESCE(sm.nama_skpd, s1.nmsatker, s2.nmskpd, gaji_pppk.satker, gaji_pppk.skpd)';
        $skpdListExpr = $skpdMode === 'baru'
            ? 'COALESCE(s2.nmskpd, s1.nmsatker, sm.source_name, sm.nama_skpd, gaji_pppk.skpd)'
            : 'COALESCE(sm.nama_skpd, s1.nmsatker, s2.nmskpd, gaji_pppk.skpd)';

        // Search
        if ($request->has('search') && $request->search) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('gaji_pppk.nama', 'like', "%{$search}%")
                    ->orWhere('gaji_pppk.nip', 'like', "%{$search}%")
                    ->orWhere('gaji_pppk.skpd', 'like', "%{$search}%")
                    ->orWhere('s1.nmsatker', 'like', "%{$search}%")
                    ->orWhere('s2.nmskpd', 'like', "%{$search}%")
                    ->orWhere('sm.source_name', 'like', "%{$search}%")
                    ->orWhere('sm.nama_skpd', 'like', "%{$search}%");
            });
        }

        $query->leftJoin('satkers as s1', function ($join) {
            $join->on('gaji_pppk.kdskpd', '=', 's1.kdskpd')
                ->on('gaji_pppk.kdsatker', '=', 's1.kdsatker');
        })
            ->leftJoin(DB::raw('(SELECT DISTINCT kdskpd, nmskpd FROM satkers) as s2'), 'gaji_pppk.kdskpd', '=', 's2.kdskpd')
            ->leftJoin(DB::raw("(SELECT mp.source_code, mp.source_name, s_ref.nama_skpd FROM skpd_mapping mp JOIN skpd s_ref ON mp.skpd_id = s_ref.id_skpd WHERE mp.type IN ('pppk', 'all')) as sm"), 'gaji_pppk.kdskpd', '=', 'sm.source_code')
            ->leftJoin('master_pegawai as mp', 'gaji_pppk.nip', '=', 'mp.nip')
            ->leftJoin('ref_eselon as re', 'mp.kdeselon', '=', 're.kd_eselon')
            ->select(
                'gaji_pppk.*',
                DB::raw("{$skpdDisplayExpr} as skpd_display"),
                DB::raw('CASE WHEN mp.kdfungsi = "00000" THEN re.uraian ELSE gaji_pppk.jabatan END as resolved_jabatan_name')
            );

        // Stats (Optimized to single query)
        $stats = (clone $query)->select(
            DB::raw('count(*) as total'),
            DB::raw('sum(gaji_pokok) as total_gaji_pokok'),
            DB::raw('sum(kotor) as total_kotor'),
            DB::raw('sum(bersih) as total_bersih')
        )->first()->toArray();
        
        // Ensure values are numbers
        $stats['total'] = (int) $stats['total'];
        $stats['total_gaji_pokok'] = (float) ($stats['total_gaji_pokok'] ?? 0);
        $stats['total_kotor'] = (float) ($stats['total_kotor'] ?? 0);
        $stats['total_bersih'] = (float) ($stats['total_bersih'] ?? 0);

        // Available periods
        $periods = GajiPppk::select('bulan', 'tahun')
            ->distinct()
            ->orderBy('tahun', 'desc')
            ->orderBy('bulan', 'desc')
            ->get();

        // Available SKPDs for current filter
        $skpdQuery = GajiPppk::select('gaji_pppk.kdskpd', DB::raw("{$skpdListExpr} as skpd"))
            ->leftJoin('satkers as s1', function ($join) {
                $join->on('gaji_pppk.kdskpd', '=', 's1.kdskpd')
                    ->on('gaji_pppk.kdsatker', '=', 's1.kdsatker');
            })
            ->leftJoin(DB::raw('(SELECT DISTINCT kdskpd, nmskpd FROM satkers) as s2'), 'gaji_pppk.kdskpd', '=', 's2.kdskpd')
            ->leftJoin(DB::raw("(SELECT mp.source_code, mp.source_name, s_ref.nama_skpd FROM skpd_mapping mp JOIN skpd s_ref ON mp.skpd_id = s_ref.id_skpd WHERE mp.type IN ('pppk', 'all')) as sm"), 'gaji_pppk.kdskpd', '=', 'sm.source_code')
            ->distinct()
            ->orderBy('skpd');

        if ($request->has('bulan') && $request->has('tahun')) {
            $skpdQuery->where('gaji_pppk.bulan', $request->bulan)->where('gaji_pppk.tahun', $request->tahun);
        }
        $skpds = $skpdQuery->get();

        $data = $query->orderBy('gaji_pppk.skpd')->orderBy('gaji_pppk.nama')
            ->paginate($request->per_page ?? 20);

        $data->getCollection()->transform(function ($item) {
            $item->skpd = $item->skpd_display;
            $item->jabatan = $item->resolved_jabatan_name ?? $item->jabatan;
            return $item;
        });

        return response()->json([
            'success' => true,
            'data' => $data,
            'stats' => $stats,
            'periods' => $periods,
            'skpds' => $skpds,
        ]);
    }

    public function show($id)
    {
        $record = GajiPppk::findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $record,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'nip' => 'required|string',
            'nama' => 'required|string',
            'golongan' => 'nullable|string',
            'kdpangkat' => 'nullable|string',
            'jabatan' => 'nullable|string',
            'skpd' => 'nullable|string',
            'satker' => 'nullable|string',
            'kdskpd' => 'nullable|string',
            'kdjenkel' => 'nullable|string',
            'pendidikan' => 'nullable|string',
            'norek' => 'nullable|string',
            'npwp' => 'nullable|string',
            'noktp' => 'nullable|string',
            'gaji_pokok' => 'nullable|numeric',
            'tunj_istri' => 'nullable|numeric',
            'tunj_anak' => 'nullable|numeric',
            'tunj_fungsional' => 'nullable|numeric',
            'tunj_struktural' => 'nullable|numeric',
            'tunj_umum' => 'nullable|numeric',
            'tunj_beras' => 'nullable|numeric',
            'tunj_pph' => 'nullable|numeric',
            'tunj_tpp' => 'nullable|numeric',
            'tunj_eselon' => 'nullable|numeric',
            'tunj_guru' => 'nullable|numeric',
            'tunj_langka' => 'nullable|numeric',
            'tunj_tkd' => 'nullable|numeric',
            'tunj_terpencil' => 'nullable|numeric',
            'tunj_khusus' => 'nullable|numeric',
            'tunj_askes' => 'nullable|numeric',
            'tunj_kk' => 'nullable|numeric',
            'tunj_km' => 'nullable|numeric',
            'pembulatan' => 'nullable|numeric',
            'kotor' => 'nullable|numeric',
            'pot_iwp' => 'nullable|numeric',
            'pot_iwp1' => 'nullable|numeric',
            'pot_iwp8' => 'nullable|numeric',
            'pot_askes' => 'nullable|numeric',
            'pot_pph' => 'nullable|numeric',
            'pot_bulog' => 'nullable|numeric',
            'pot_taperum' => 'nullable|numeric',
            'pot_sewa' => 'nullable|numeric',
            'pot_hutang' => 'nullable|numeric',
            'pot_korpri' => 'nullable|numeric',
            'pot_irdhata' => 'nullable|numeric',
            'pot_koperasi' => 'nullable|numeric',
            'pot_jkk' => 'nullable|numeric',
            'pot_jkm' => 'nullable|numeric',
            'total_potongan' => 'nullable|numeric',
            'bersih' => 'nullable|numeric',
            'bulan' => 'required|integer|min:1|max:12',
            'tahun' => 'required|integer|min:2000',
            'jenis_gaji' => 'nullable|string',
        ]);

        // Check if posted
        if (PayrollPosting::isLocked($validated['tahun'], $validated['bulan'], 'PPPK')) {
            return response()->json([
                'success' => false,
                'message' => "Periode {$validated['bulan']}/{$validated['tahun']} sudah di-POSTING (Dikunci) dan tidak dapat diubah."
            ], 403);
        }

        $record = GajiPppk::create($validated);
        $this->clearDashboardCache();

        return response()->json([
            'success' => true,
            'message' => 'Data gaji PPPK berhasil ditambahkan',
            'data' => $record,
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $record = GajiPppk::findOrFail($id);

        $validated = $request->validate([
            'nip' => 'sometimes|string',
            'nama' => 'sometimes|string',
            'golongan' => 'nullable|string',
            'kdpangkat' => 'nullable|string',
            'jabatan' => 'nullable|string',
            'skpd' => 'nullable|string',
            'satker' => 'nullable|string',
            'kdskpd' => 'nullable|string',
            'kdjenkel' => 'nullable|string',
            'pendidikan' => 'nullable|string',
            'norek' => 'nullable|string',
            'npwp' => 'nullable|string',
            'noktp' => 'nullable|string',
            'gaji_pokok' => 'nullable|numeric',
            'tunj_istri' => 'nullable|numeric',
            'tunj_anak' => 'nullable|numeric',
            'tunj_fungsional' => 'nullable|numeric',
            'tunj_struktural' => 'nullable|numeric',
            'tunj_umum' => 'nullable|numeric',
            'tunj_beras' => 'nullable|numeric',
            'tunj_pph' => 'nullable|numeric',
            'tunj_tpp' => 'nullable|numeric',
            'tunj_eselon' => 'nullable|numeric',
            'tunj_guru' => 'nullable|numeric',
            'tunj_langka' => 'nullable|numeric',
            'tunj_tkd' => 'nullable|numeric',
            'tunj_terpencil' => 'nullable|numeric',
            'tunj_khusus' => 'nullable|numeric',
            'tunj_askes' => 'nullable|numeric',
            'tunj_kk' => 'nullable|numeric',
            'tunj_km' => 'nullable|numeric',
            'pembulatan' => 'nullable|numeric',
            'kotor' => 'nullable|numeric',
            'pot_iwp' => 'nullable|numeric',
            'pot_iwp1' => 'nullable|numeric',
            'pot_iwp8' => 'nullable|numeric',
            'pot_askes' => 'nullable|numeric',
            'pot_pph' => 'nullable|numeric',
            'pot_bulog' => 'nullable|numeric',
            'pot_taperum' => 'nullable|numeric',
            'pot_sewa' => 'nullable|numeric',
            'pot_hutang' => 'nullable|numeric',
            'pot_korpri' => 'nullable|numeric',
            'pot_irdhata' => 'nullable|numeric',
            'pot_koperasi' => 'nullable|numeric',
            'pot_jkk' => 'nullable|numeric',
            'pot_jkm' => 'nullable|numeric',
            'total_potongan' => 'nullable|numeric',
            'bersih' => 'nullable|numeric',
            'bulan' => 'sometimes|integer|min:1|max:12',
            'tahun' => 'sometimes|integer|min:2000',
            'jenis_gaji' => 'nullable|string',
        ]);

        // Check if posted (either current or new period)
        if (PayrollPosting::isLocked($record->tahun, $record->bulan, 'PPPK')) {
            return response()->json([
                'success' => false,
                'message' => "Periode saat ini ({$record->bulan}/{$record->tahun}) sudah di-POSTING (Dikunci) dan tidak dapat diubah."
            ], 403);
        }

        if (isset($validated['bulan']) && isset($validated['tahun'])) {
            if (PayrollPosting::isLocked($validated['tahun'], $validated['bulan'], 'PPPK')) {
                return response()->json([
                    'success' => false,
                    'message' => "Periode baru ({$validated['bulan']}/{$validated['tahun']}) sudah di-POSTING (Dikunci) dan tidak dapat digunakan."
                ], 403);
            }
        }

        $record->update($validated);
        $this->clearDashboardCache();

        return response()->json([
            'success' => true,
            'message' => 'Data gaji PPPK berhasil diperbarui',
            'data' => $record,
        ]);
    }

    public function destroy($id)
    {
        $record = GajiPppk::findOrFail($id);

        // Check if posted
        if (PayrollPosting::isLocked($record->tahun, $record->bulan, 'PPPK')) {
            return response()->json([
                'success' => false,
                'message' => "Periode {$record->bulan}/{$record->tahun} sudah di-POSTING (Dikunci) dan data tidak dapat dihapus."
            ], 403);
        }

        $record->delete();
        $this->clearDashboardCache();

        return response()->json([
            'success' => true,
            'message' => 'Data gaji PPPK berhasil dihapus',
        ]);
    }

    /**
     * Export Gaji PPPK data to Excel
     */
    public function exportExcel(Request $request)
    {
        $filters = [
            'bulan' => $request->bulan,
            'tahun' => $request->tahun,
            'kdskpd' => $request->kdskpd,
            'jenis_gaji' => $request->jenis_gaji,
            'search' => $request->search,
            'skpd_mode' => $request->input('skpd_mode', 'induk'),
        ];

        $bulan = $request->bulan ? str_pad($request->bulan, 2, '0', STR_PAD_LEFT) : 'ALL';
        $tahun = $request->tahun ?? date('Y');
        $filename = "Gaji_PPPK_{$tahun}_{$bulan}.xlsx";

        return Excel::download(new GajiPppkExport($filters), $filename);
    }
}
