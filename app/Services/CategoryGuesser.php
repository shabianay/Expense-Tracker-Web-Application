<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Transaction;

/** Menebak kategori pengguna dari catatan transaksi (notifikasi) atau isi struk. */
class CategoryGuesser
{
    /** [jenis, nama kategori yang cocok, kata kunci di teks]. Yang pertama cocok dipakai. */
    private const RULES = [
        ['expense', 'coffee|kopi|ngopi', 'kopi|coffee|cafe|kafe|starbucks|janji jiwa|kenangan|fore|tuku|espresso|latte'],
        ['expense', 'health|kesehatan|obat', 'apotek|apotik|farma|klinik|clinic|dokter|rumah sakit|rsud|halodoc|k-24|guardian|watsons|obat'],
        ['expense', 'transport|transportasi|bensin|kendaraan', 'pertamina|spbu|shell|pertalite|pertamax|bensin|parkir|parking|goride|gocar|grab|gojek|maxim|bluebird|krl|kai|mrt|transjakarta|tol|e-?toll'],
        ['expense', 'travel|liburan|perjalanan', 'traveloka|tiket\.com|hotel|airbnb|agoda|booking\.com|garuda|lion air|citilink|airasia'],
        ['expense', 'gaming|game|hiburan', 'steam|garena|mobile legends|playstation|nintendo|codashop|unipin|google play|game'],
        ['expense', 'pets|hewan|peliharaan', 'petshop|pet shop|petcare|dokter hewan|whiskas|royal canin'],
        ['expense', 'clothing|pakaian|baju', 'uniqlo|h&m|zara|matahari|ramayana|fashion|distro|baju|sepatu'],
        ['expense', 'sports|olahraga', 'gym|fitness|futsal|badminton|decathlon|sport'],
        ['expense', 'food|makan|makanan|makan & minum', 'gofood|grabfood|shopeefood|resto|restoran|restaurant|rumah makan|warung|warteg|bakso|mie|nasi|ayam|sate|soto|padang|bakery|roti|kfc|mcd|mcdonald|mcdonalds|burger|pizza|hokben|solaria|kantin|martabak|dine in'],
        ['expense', 'shopping|belanja', 'indomaret|alfamart|alfamidi|superindo|hypermart|transmart|lotte|carrefour|supermarket|minimarket|swalayan|mart|tokopedia|shopee|lazada|blibli|tiktok|toko|mall'],
        ['income', 'salary|gaji', 'gaji|payroll|salary|thr'],
        ['income', 'investment|investasi', 'dividen|bunga|bibit|ajaib|stockbit|reksa ?dana|deposito'],
    ];

    /** Kategori terbaik, atau null kalau tidak ada yang cocok. */
    public function guess(int $userId, string $type, string $text, ?string $note = null): ?Category
    {
        // Belajar dari pengguna: catatan yang sama dulu dimasukkan ke kategori apa?
        if ($note !== null && $note !== '') {
            $previous = Transaction::with('category')
                ->where('user_id', $userId)->where('type', $type)->where('note', $note)
                ->latest('updated_at')->latest('id')->first();
            if ($previous?->category && $previous->category->name !== 'Uncategorized') {
                return $previous->category;
            }
        }

        $categories = Category::where('user_id', $userId)->where('type', $type)->orderBy('sort_order')->get();

        foreach (self::RULES as [$ruleType, $names, $keywords]) {
            if ($ruleType !== $type || ! preg_match("/\\b($keywords)\\b/iu", $text)) {
                continue;
            }
            $match = $categories->first(fn (Category $c) => preg_match("/^($names)$/iu", trim($c->name)));
            if ($match) {
                return $match;
            }
        }

        // Nama kategori buatan pengguna sendiri yang disebut di teks.
        return $categories->first(fn (Category $c) => mb_strlen($c->name) >= 4
            && preg_match('/\b'.preg_quote($c->name, '/').'\b/iu', $text));
    }

    /** Untuk pencatatan otomatis, transaksi selalu harus punya kategori. */
    public function guessOrDefault(int $userId, string $type, string $text, ?string $note = null): Category
    {
        return $this->guess($userId, $type, $text, $note) ?? Category::firstOrCreate(
            ['user_id' => $userId, 'type' => $type, 'name' => 'Uncategorized'],
            ['icon' => 'circle', 'color' => '#9CA3AF', 'sort_order' => 999],
        );
    }
}
