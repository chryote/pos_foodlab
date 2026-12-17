<?php

namespace App\Http\Controllers;

use App\Support\Documents;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Cetak dokumen PDF: dibuka di tab baru (inline). Rute dipasang di dalam panel Filament (login & middleware panel berlaku). */
class DocumentController extends Controller
{
    public function show(Request $request, string $doc): StreamedResponse
    {
        abort_unless(Documents::exists($doc), 404);

        $record = Documents::find($doc, $request->query('id'));
        abort_if($request->query('id') && ! $record, 404);
        abort_unless(Documents::authorize($doc, $record), 403);

        return Documents::render($doc, $record, $request->query(), inline: true);
    }
}
