<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Erp\ErpMasterSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ErpSyncController extends Controller
{
    public function masterData(Request $request, ErpMasterSyncService $sync): JsonResponse
    {
        $data = $request->validate([
            'companies' => ['sometimes', 'array'],
            'companies.*.erp_id' => ['required', 'integer', 'min:1'],
            'companies.*.name' => ['required', 'string', 'max:255'],
            'companies.*.series' => ['sometimes', 'integer', 'min:1'],
            'companies.*.code' => ['sometimes', 'nullable', 'string', 'max:50'],
            'companies.*.type' => ['required', 'string', 'max:30'],
            'companies.*.is_active' => ['sometimes', 'boolean'],
            'outlets' => ['sometimes', 'array'],
            'outlets.*.erp_id' => ['required', 'integer', 'min:1'],
            'outlets.*.company_erp_id' => ['required', 'integer', 'min:1'],
            'outlets.*.code' => ['sometimes', 'nullable', 'string', 'max:50'],
            'outlets.*.name' => ['required', 'string', 'max:255'],
            'outlets.*.address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'outlets.*.is_active' => ['sometimes', 'boolean'],
            'employees' => ['sometimes', 'array'],
            'employees.*.erp_id' => ['required', 'integer', 'min:1'],
            'employees.*.company_erp_id' => ['required', 'integer', 'min:1'],
            'employees.*.name' => ['required', 'string', 'max:150'],
            'employees.*.jenis_kelamin' => ['sometimes', 'nullable', 'in:L,P'],
            'employees.*.no_hp' => ['sometimes', 'nullable', 'string', 'max:50'],
            'employees.*.email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'employees.*.employment_type' => ['sometimes', 'in:tetap,paruh_waktu'],
            'employees.*.base_salary' => ['sometimes', 'numeric', 'min:0'],
            'employees.*.joined_at' => ['sometimes', 'nullable', 'date'],
            'employees.*.ended_at' => ['sometimes', 'nullable', 'date'],
            'employees.*.status' => ['sometimes', 'in:aktif,nonaktif'],
        ]);

        $counts = $sync->applyBatch($data);

        return response()->json([
            'status' => 'ok',
            'synced' => $counts,
        ]);
    }
}
