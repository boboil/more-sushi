<?php

namespace App\Models;

use App\Services\Salary\SalaryPool;
use Illuminate\Database\Eloquent\Model;

/**
 * Каса за день і відсоток від неї, що йде у фонд зарплати.
 *
 * @property int $id
 * @property \Illuminate\Support\Carbon $date
 * @property string $cash
 * @property string|null $salads_cash Виторг салатів (для надбавки касирам)
 * @property string|null $drinks_cash Виторг напоїв (для надбавки касирам)
 * @property string $pool_percent
 * @property int|null $entered_by
 */
class SalaryDay extends Model
{
    protected $table = 'salary_days';

    protected $fillable = ['date', 'cash', 'salads_cash', 'drinks_cash', 'pool_percent', 'entered_by', 'synced_at'];

    protected $casts = [
        'date' => 'date',
        'cash' => 'decimal:2',
        'salads_cash' => 'decimal:2',
        'drinks_cash' => 'decimal:2',
        'pool_percent' => 'decimal:2',
        'synced_at' => 'datetime',
    ];

    public function pool(): float
    {
        return round((float) $this->cash * (float) $this->pool_percent / 100, 2);
    }

    /** Надбавка касирам за день: відсоток від салатів + відсоток від напоїв. */
    public function cashierBonus(): float
    {
        return round(
            (float) $this->salads_cash * SalaryPool::CASHIER_SALADS_PERCENT / 100
            + (float) $this->drinks_cash * SalaryPool::CASHIER_DRINKS_PERCENT / 100,
            2
        );
    }
}
