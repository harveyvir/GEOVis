<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Services\GeoVis\Onboarding\BrandDeletionService;
use App\Services\GeoVis\Onboarding\BrandSetupService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;

class BrandController extends Controller
{
    public function index(BrandSetupService $setup): View
    {
        $brands = Brand::query()->withCount(['prompts', 'topics'])->withExists('prompts')
            ->orderBy('name')->orderBy('id')->paginate(15);

        return view('brands.index', [
            'brands' => $brands,
            'setupStates' => $brands->getCollection()->mapWithKeys(
                fn (Brand $brand): array => [$brand->id => $setup->state($brand)],
            ),
        ]);
    }

    public function edit(Brand $brand, BrandSetupService $setup): View
    {
        return view('brands.edit', [
            'brand' => $brand->loadCount(['prompts', 'topics']),
            'setupState' => $setup->state($brand),
        ]);
    }

    public function update(Brand $brand, Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160', Rule::unique('brands', 'name')->ignore($brand->id)],
            'website_url' => ['nullable', 'url:http,https', 'max:255'],
            'language' => ['required', Rule::in(array_unique(['en', 'zh-CN', $brand->language]))],
        ]);
        $brand->update($validated);

        return redirect()->route('brands.edit', $brand)->with('status', __('Brand settings saved.'));
    }

    public function destroy(Brand $brand, Request $request, BrandDeletionService $deletion): RedirectResponse
    {
        $request->validate([
            'confirmation' => ['required', 'string', Rule::in([$brand->name])],
        ]);
        $name = $brand->name;
        try {
            $deletion->delete($brand);
        } catch (InvalidArgumentException $exception) {
            return redirect()->route('brands.edit', $brand)->withErrors(['confirmation' => $exception->getMessage()]);
        }

        return redirect()->route('brands.index')->with('status', __('Brand :brand and its monitoring data deleted.', ['brand' => $name]));
    }
}
