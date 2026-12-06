<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')
            ->where(fn ($query) => $query->whereNull('role')->orWhere('role', '!=', 'Administrator'))
            ->whereNotExists(fn ($query) => $query->select(DB::raw(1))
                ->from('identity_verifications')
                ->whereColumn('identity_verifications.user_id', 'users.id'))
            ->update(['verification_status' => 'Pending', 'verification_decision_reason' => null]);
    }

    public function down(): void
    {
        DB::table('users')
            ->where(fn ($query) => $query->whereNull('role')->orWhere('role', '!=', 'Administrator'))
            ->whereNotExists(fn ($query) => $query->select(DB::raw(1))
                ->from('identity_verifications')
                ->whereColumn('identity_verifications.user_id', 'users.id'))
            ->update(['verification_status' => 'Verified']);
    }
};
