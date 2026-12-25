<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TransactionController extends Controller
{
    public function index()
    {
        return redirect()->route('dashboard');
    }

    public function show(Transaction $transaction)
    {
        return redirect()->route('transactions.edit', $transaction);
    }

    public function create(Request $request)
    {
        $type = $this->requestedType($request);
        $categories = Category::where('user_id', $this->getUserId())->orderBy('type')->orderBy('sort_order')->get();

        return view('app.transactions.create', compact('categories', 'type'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate($this->rules($request));

        Transaction::create([
            'user_id' => $this->getUserId(),
            'amount' => $validated['amount'],
            'type' => $validated['type'],
            'category_id' => $validated['category_id'],
            'note' => $validated['note'] ?? null,
            'transaction_date' => $validated['date'],
        ]);

        return redirect()->route('dashboard')->with('success', 'Transaksi berhasil ditambahkan.');
    }

    public function edit(Transaction $transaction)
    {
        $this->ensureOwnedByUser($transaction);

        $type = $transaction->type;
        $categories = Category::where('user_id', $this->getUserId())->orderBy('type')->orderBy('sort_order')->get();

        return view('app.transactions.edit', compact('transaction', 'categories', 'type'));
    }

    public function update(Request $request, Transaction $transaction)
    {
        $this->ensureOwnedByUser($transaction);

        $validated = $request->validate($this->rules($request));

        $transaction->update([
            'amount' => $validated['amount'],
            'type' => $validated['type'],
            'category_id' => $validated['category_id'],
            'note' => $validated['note'] ?? null,
            'transaction_date' => $validated['date'],
        ]);

        return redirect()->route('dashboard')->with('success', 'Transaksi berhasil diperbarui.');
    }

    /** Aturan validasi untuk simpan & ubah transaksi. */
    private function rules(Request $request): array
    {
        return [
            // decimal(15,2): nilai di atas ini ditolak database (error 500 di MariaDB).
            'amount' => 'required|numeric|min:0.01|max:9999999999999.99',
            'type' => 'required|in:income,expense',
            // Kategori harus milik pengguna ini dan sejenis dengan transaksinya.
            'category_id' => ['required', Rule::exists('categories', 'id')
                ->where('user_id', $this->getUserId())
                ->where('type', (string) $request->input('type'))],
            'note' => 'nullable|string|max:255',
            // Kolom TIMESTAMP (MariaDB 11.4) hanya menampung 1970-2038.
            'date' => 'required|date|after_or_equal:1970-01-02|before:2038-01-19',
        ];
    }

    public function destroy(Transaction $transaction)
    {
        $this->ensureOwnedByUser($transaction);

        $transaction->delete();

        return redirect()->route('dashboard')->with('success', 'Transaksi berhasil dihapus.');
    }
}
