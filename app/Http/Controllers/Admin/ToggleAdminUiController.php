<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Support\AdminUi;
use App\Http\Controllers\Controller;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Flips the signed-in admin between the classic and the compact admin
 * layout, then sends them back to the page they were on.
 */
class ToggleAdminUiController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        AdminUi::toggle($request->user());

        return redirect()->back(fallback: Filament::getPanel('admin')->getUrl());
    }
}
