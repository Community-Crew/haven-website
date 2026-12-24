<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Support\AdminLocale;
use App\Http\Controllers\Controller;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Switches the signed-in admin between an English and a Dutch admin, then
 * sends them back to the page they were on.
 */
class ToggleAdminLocaleController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        AdminLocale::toggle($request->user());

        return redirect()->back(fallback: Filament::getPanel('admin')->getUrl());
    }
}
