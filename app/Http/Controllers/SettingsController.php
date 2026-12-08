<?php

namespace App\Http\Controllers;

use App\Support\ClientMode;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Settings shared by every client (see App\Support\ClientMode).
 *
 *  GET  /api/settings  any authenticated user (the phones read it to show
 *                      or hide QR generation).
 *  POST /api/settings  administrators: { "client_mode": "qr" | "barcode" }.
 */
class SettingsController extends Controller
{
    public function show()
    {
        return response()->json(ClientMode::present());
    }

    public function update(Request $request)
    {
        $validated = $request->validate([
            'client_mode' => ['required', 'string', Rule::in(ClientMode::MODES)],
        ]);

        ClientMode::set($validated['client_mode']);

        return response()->json(ClientMode::present());
    }
}
