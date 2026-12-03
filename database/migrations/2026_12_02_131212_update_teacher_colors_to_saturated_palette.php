<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const SATURATED_COLORS = [
        '#B91C1C',
        '#C2410C',
        '#A16207',
        '#4D7C0F',
        '#15803D',
        '#0F766E',
        '#0E7490',
        '#0369A1',
        '#1D4ED8',
        '#4338CA',
        '#6D28D9',
        '#7E22CE',
        '#A21CAF',
        '#BE185D',
        '#BE123C',
        '#78350F',
    ];

    private const PREVIOUS_COLORS = [
        '#F4DCDD',
        '#F5E3D0',
        '#F3ECCF',
        '#E6EDCF',
        '#D9EAD8',
        '#D4EAE7',
        '#D7E8F3',
        '#DDE0F2',
        '#E7DDF1',
        '#F0DDE9',
        '#E9E2D6',
        '#DFE8E8',
        '#EADFD3',
        '#DCE8D5',
        '#E4E0EF',
        '#F2E5D8',
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $this->assignColors(self::SATURATED_COLORS);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $this->assignColors(self::PREVIOUS_COLORS);
    }

    /**
     * @param  list<string>  $colors
     */
    private function assignColors(array $colors): void
    {
        DB::transaction(function () use ($colors): void {
            DB::table('teachers')
                ->orderBy('id')
                ->pluck('id')
                ->each(function (int $teacherId, int $index) use ($colors): void {
                    DB::table('teachers')
                        ->where('id', $teacherId)
                        ->update(['color' => $colors[$index % count($colors)]]);
                });
        });
    }
};
