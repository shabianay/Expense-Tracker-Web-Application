<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CategoryController extends Controller
{
    private const RULES = [
        'name' => 'required|string|max:255',
        'type' => 'required|in:income,expense',
        // Ikon: nama ikon bawaan atau emoji (form membatasi 20 karakter).
        'icon' => 'nullable|string|max:20',
        // Warna dipakai di atribut style: hanya hex (#rgb, #rrggbb, #rrggbbaa).
        'color' => ['nullable', 'string', 'regex:/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/'],
    ];

    public function index()
    {
        $userId = $this->getUserId();
        $expenseCategories = Category::where('user_id', $userId)->where('type', 'expense')->withCount('transactions')->orderBy('sort_order')->get();
        $incomeCategories = Category::where('user_id', $userId)->where('type', 'income')->withCount('transactions')->orderBy('sort_order')->get();

        return view('app.categories.index', compact('expenseCategories', 'incomeCategories'));
    }

    public function show(Category $category)
    {
        return redirect()->route('categories.edit', $category);
    }

    public function create()
    {
        return view('app.categories.create');
    }

    public function store(Request $request)
    {
        $userId = $this->getUserId();

        $validated = $request->validate(self::RULES);

        $maxOrder = Category::where('user_id', $userId)->where('type', $validated['type'])->max('sort_order');

        Category::create([
            'user_id' => $userId,
            'name' => $validated['name'],
            'type' => $validated['type'],
            'icon' => $validated['icon'] ?? 'circle',
            'color' => $validated['color'] ?? '#4D96FF',
            'sort_order' => ($maxOrder ?? 0) + 1,
        ]);

        return redirect()->route('categories.index')->with('success', 'Kategori berhasil ditambahkan.');
    }

    public function edit(Category $category)
    {
        $this->ensureOwnedByUser($category);

        return view('app.categories.edit', compact('category'));
    }

    public function update(Request $request, Category $category)
    {
        $this->ensureOwnedByUser($category);

        $validated = $request->validate(self::RULES);

        // Transaksi menyimpan jenisnya sendiri: kategori yang sudah dipakai tidak boleh pindah jenis,
        // kalau tidak transaksi "expense" bisa berada di kategori "income" (laporan jadi kacau).
        if ($validated['type'] !== $category->type && $category->transactions()->exists()) {
            throw ValidationException::withMessages([
                'type' => 'Kategori ini sudah dipakai transaksi, jadi jenisnya tidak bisa diubah. Buat kategori baru untuk jenis lain.',
            ]);
        }

        $category->update([
            'name' => $validated['name'],
            'type' => $validated['type'],
            'icon' => $validated['icon'] ?? 'circle',
            'color' => $validated['color'] ?? '#4D96FF',
        ]);

        return redirect()->route('categories.index')->with('success', 'Kategori berhasil diperbarui.');
    }

    public function destroy(Category $category)
    {
        $this->ensureOwnedByUser($category);

        $userId = $this->getUserId();
        // Cari "Uncategorized" lain selain kategori yang dihapus. Dulu kategori "Uncategorized"
        // yang dihapus memindahkan transaksi ke dirinya sendiri, lalu cascade ikut menghapusnya.
        $uncategorized = Category::where('user_id', $userId)
            ->where('type', $category->type)
            ->where('name', 'Uncategorized')
            ->whereKeyNot($category->getKey())
            ->first()
            ?? Category::create([
                'user_id' => $userId, 'name' => 'Uncategorized', 'type' => $category->type,
                'icon' => 'circle', 'color' => '#9CA3AF', 'sort_order' => 999,
            ]);

        Transaction::where('category_id', $category->id)->update(['category_id' => $uncategorized->id]);
        $category->delete();

        return redirect()->route('categories.index')->with('success', 'Kategori berhasil dihapus.');
    }

    public function reorder(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => 'required|array|max:500',
            'ids.*' => ['required', 'integer', 'distinct',
                Rule::exists('categories', 'id')->where('user_id', $this->getUserId())],
        ]);

        foreach ($validated['ids'] as $index => $id) {
            Category::where('user_id', $this->getUserId())->where('id', $id)->update(['sort_order' => $index + 1]);
        }

        return response()->json(['success' => true]);
    }
}
