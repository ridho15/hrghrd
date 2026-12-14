<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Support\Access;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Brand/anak usaha. Hanya Super Admin/HR pusat. Cabang dipilihkan brand-nya di form cabang;
 * Admin Brand dibuat dari form karyawan (peran "Admin Brand").
 */
class BrandController extends Controller
{
    public function index(): View
    {
        abort_unless(Access::admin() || Access::hr(), 403);
        $brands = Brand::withCount('branches')->with(['branches:id,name,brand_id', 'admins:id,name,email,brand_id'])->orderBy('name')->get();

        return view('brands', compact('brands'));
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(Access::admin() || Access::hr(), 403);
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'code' => 'required|string|max:30|alpha_dash|unique:brands,code',
        ]);
        $brand = Brand::create(['name' => trim($data['name']), 'code' => strtoupper($data['code'])]);
        Audit::record('brand', $brand->id, 'create', $brand->name);

        return back()->with('ok', "Brand {$brand->name} ditambahkan.");
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        abort_unless(Access::admin() || Access::hr(), 403);
        $brand = Brand::findOrFail($id);
        $data = $request->validate(['name' => 'required|string|max:100', 'active' => 'nullable|boolean']);
        $before = $brand->only(['name', 'active']);
        $brand->update(['name' => trim($data['name']), 'active' => $request->boolean('active')]);
        Audit::record('brand', $brand->id, 'update', null, $before, $brand->only(['name', 'active']));

        return back()->with('ok', "Brand {$brand->name} diperbarui.");
    }
}
