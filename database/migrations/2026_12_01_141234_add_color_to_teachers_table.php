<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('teachers', function (Blueprint $table) {
            $table->string('color', 7)->default('#E6EDCF');
        });

        DB::table('teachers')->select('id')->orderBy('id')->get()->each(function (object $teacher): void {
            DB::table('teachers')
                ->where('id', $teacher->id)
                ->update(['color' => self::pastelColor()]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('teachers', function (Blueprint $table) {
            $table->dropColumn('color');
        });
    }

    private static function pastelColor(): string
    {
        $colors = [
            '#F4DCDD', '#F5E3D0', '#F3ECCF', '#E6EDCF',
            '#D9EAD8', '#D4EAE7', '#D7E8F3', '#DDE0F2',
            '#E7DDF1', '#F0DDE9', '#E9E2D6', '#DFE8E8',
            '#EADFD3', '#DCE8D5', '#E4E0EF', '#F2E5D8',
        ];

        return $colors[array_rand($colors)];
    }
};
