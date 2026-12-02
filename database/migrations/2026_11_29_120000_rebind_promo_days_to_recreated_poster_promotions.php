<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * У Poster пересоздали акції днів (93–96 видалено): прив'язуємо дні до нових.
 * Оновлюємо лише ті дні, що досі на старій акції, — ручну прив'язку з адмінки не чіпаємо.
 * Пн (#91) не змінювався.
 */
return new class extends Migration
{
    /** день => [стара акція, нова акція] */
    private const PROMOTIONS = [
        2 => [93, 100], // Вт: від 700 грн — Запечене Тріо або дві піци
        3 => [94, 97],  // Ср: Роли 2+1
        4 => [95, 98],  // Чт: від 900 грн — Червоний дракон (тепер товар Poster 1432, а не 702)
        7 => [96, 99],  // Нд: Піца Тоні Монтана до кожного сету
    ];

    public function up(): void
    {
        foreach (self::PROMOTIONS as $weekday => [$old, $new]) {
            DB::table('promo_days')->where('weekday', $weekday)->where('poster_promotion_id', $old)->update(['poster_promotion_id' => $new]);
        }
        // подарунок четверга в Poster тепер інший товар — переносимо показ картки, якщо його задали
        $thursday = DB::table('promo_days')->where('weekday', 4)->first();
        if ($thursday && $thursday->gift_display) {
            $display = array_map(fn (array $row) => (int) ($row['poster_id'] ?? 0) === 702 ? ['poster_id' => 1432] + $row : $row, json_decode($thursday->gift_display, true) ?: []);
            DB::table('promo_days')->where('id', $thursday->id)->update(['gift_display' => json_encode($display)]);
        }
    }

    public function down(): void
    {
        foreach (self::PROMOTIONS as $weekday => [$old, $new]) {
            DB::table('promo_days')->where('weekday', $weekday)->where('poster_promotion_id', $new)->update(['poster_promotion_id' => $old]);
        }
    }
};
