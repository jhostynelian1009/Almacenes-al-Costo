<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SavePromotionRequest;
use App\Http\Requests\Admin\UpdatePromotionStatusRequest;
use App\Models\Promotion;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Coupons are never deleted, only deactivated: orders keep a reference to the one they used.
 */
class PromotionController extends Controller
{
    private const PER_PAGE = 15;

    public function index(): View
    {
        return view('admin.promotions.index', [
            'promotions' => Promotion::query()->orderByDesc('id')->paginate(self::PER_PAGE),
        ]);
    }

    public function create(): View
    {
        return view('admin.promotions.create');
    }

    public function store(SavePromotionRequest $request): RedirectResponse
    {
        Promotion::query()->create($request->validated());

        return to_route('admin.promotions.index')
            ->with('success', 'Cupón creado correctamente.');
    }

    public function edit(Promotion $promotion): View
    {
        return view('admin.promotions.edit', [
            'promotion' => $promotion,
        ]);
    }

    public function update(SavePromotionRequest $request, Promotion $promotion): RedirectResponse
    {
        // Fields left out of the form mean "no limit", the same as when they are empty.
        $promotion->update([
            'starts_at' => null,
            'ends_at' => null,
            'max_uses' => null,
            ...$request->validated(),
        ]);

        return to_route('admin.promotions.index')
            ->with('success', 'Cupón actualizado correctamente.');
    }

    public function updateStatus(UpdatePromotionStatusRequest $request, Promotion $promotion): RedirectResponse
    {
        $promotion->update([
            'is_active' => $request->validated('is_active'),
        ]);

        return to_route('admin.promotions.index')
            ->with('success', $promotion->is_active
                ? 'Cupón activado correctamente.'
                : 'Cupón desactivado correctamente.');
    }
}
