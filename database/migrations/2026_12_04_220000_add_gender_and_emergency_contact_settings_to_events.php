<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            if (! Schema::hasColumn('events', 'gender_restriction')) {
                $table->string('gender_restriction', 16)->default('all')->after('age_category');
            }
            if (! Schema::hasColumn('events', 'emergency_contact_mode')) {
                $table->string('emergency_contact_mode', 16)->default('required')->after('form_presets');
            }
        });

        Schema::table('audition_participants', function (Blueprint $table) {
            $table->string('emergency_contact_name', 150)->nullable()->change();
            $table->string('emergency_contact_phone', 30)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('audition_participants', function (Blueprint $table) {
            $table->string('emergency_contact_name', 150)->nullable(false)->change();
            $table->string('emergency_contact_phone', 30)->nullable(false)->change();
        });

        Schema::table('events', function (Blueprint $table) {
            $columns = [];
            if (Schema::hasColumn('events', 'gender_restriction')) {
                $columns[] = 'gender_restriction';
            }
            if (Schema::hasColumn('events', 'emergency_contact_mode')) {
                $columns[] = 'emergency_contact_mode';
            }
            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
