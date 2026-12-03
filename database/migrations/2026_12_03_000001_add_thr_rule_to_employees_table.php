<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('employees', 'thr_rule')) {
            Schema::table('employees', function (Blueprint $table) {
                $table->string('thr_rule', 10)->default('new')->after('uang_jaga_malam');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('employees', 'thr_rule')) {
            Schema::table('employees', fn (Blueprint $table) => $table->dropColumn('thr_rule'));
        }
    }
};
