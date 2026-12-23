<?php

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * Panel SPV Regional di POS sudah dinonaktifkan; seluruh konfirmasi setoran
 * kas, persetujuan order bahan, dan persetujuan retur langsung menuju dasbor Admin.
 */
class SpvController extends Controller
{
    public function dashboard(Request $request): never
    {
        abort(404);
    }

    public function verifyCredential(Request $request): never
    {
        abort(404);
    }

    public function verifyFace(Request $request): never
    {
        abort(404);
    }

    public function takeHandover(Request $request): never
    {
        abort(404);
    }

    public function markHandoverDeposited(Request $request): never
    {
        abort(404);
    }

    public function logout(Request $request): never
    {
        abort(404);
    }
}
