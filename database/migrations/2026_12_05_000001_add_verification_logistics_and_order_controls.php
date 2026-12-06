<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('first_name', 60)->nullable();
            $table->string('middle_initial', 8)->nullable();
            $table->string('last_name', 60)->nullable();
            $table->json('roles')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('email_otp_hash', 255)->nullable();
            $table->timestamp('email_otp_expires_at')->nullable();
            $table->unsignedTinyInteger('email_otp_attempts')->default(0);
            $table->string('verification_status', 20)->default('Pending');
            $table->string('verification_decision_reason', 500)->nullable();
        });

        Schema::table('organizations', function (Blueprint $table) {
            $table->unsignedInteger('logistics_fee')->default(0);
        });

        Schema::table('crops', function (Blueprint $table) {
            $table->timestamp('approved_at')->nullable();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedInteger('subtotal')->default(0);
            $table->unsignedInteger('logistics_fee')->default(0);
            $table->boolean('near_expiry')->default(false);
            $table->timestamp('near_expiry_acknowledged_at')->nullable();
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->date('best_before_on')->nullable();
            $table->boolean('near_expiry')->default(false);
        });

        Schema::create('identity_verifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('id_type', 80);
            $table->string('id_number_hash', 64)->unique();
            $table->string('name', 160);
            $table->string('path', 200);
            $table->string('original_name', 160);
            $table->string('mime', 60);
            $table->unsignedInteger('size');
            $table->string('status', 20)->default('Pending');
            $table->string('decision_reason', 500)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });

        // Preserve legacy email access so existing users can sign in and submit the new ID check.
        foreach (DB::table('users')->select(['id', 'name', 'role', 'organization_id', 'created_at'])->get() as $user) {
            $parts = preg_split('/\s+/', trim((string) $user->name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $first = array_shift($parts) ?? '';
            $last = count($parts) ? array_pop($parts) : '';
            $middle = $parts ? mb_substr(array_shift($parts), 0, 1) : null;
            $formatted = trim(implode(' ', array_filter([$first, $middle ? $middle.'.' : null, $last])));
            $roles = match ($user->role) {
                'Administrator' => ['admin'],
                'Representative' => ['buyer', 'seller'],
                default => ['buyer'],
            };
            DB::table('users')->where('id', $user->id)->update([
                'first_name' => $first,
                'middle_initial' => $middle,
                'last_name' => $last,
                'name' => $formatted,
                'roles' => json_encode($roles),
                'email_verified_at' => $user->created_at ?? now(),
                'verification_status' => $user->role === 'Administrator' ? 'Verified' : 'Pending',
            ]);
            if ($user->organization_id && $user->role === 'Representative') {
                DB::table('organizations')->where('id', $user->organization_id)->update(['representative' => $formatted]);
            }
        }

        DB::table('orders')->where('subtotal', 0)->update(['subtotal' => DB::raw('total')]);
        DB::table('crops')->where('status', 'Active')->update(['approved_at' => now()]);
    }

    public function down(): void
    {
        Schema::dropIfExists('identity_verifications');
        Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn(['best_before_on', 'near_expiry']));
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn(['subtotal', 'logistics_fee', 'near_expiry', 'near_expiry_acknowledged_at']));
        Schema::table('crops', fn (Blueprint $table) => $table->dropColumn('approved_at'));
        Schema::table('organizations', fn (Blueprint $table) => $table->dropColumn('logistics_fee'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn([
            'first_name', 'middle_initial', 'last_name', 'roles', 'email_verified_at', 'email_otp_hash', 'email_otp_expires_at',
            'email_otp_attempts', 'verification_status', 'verification_decision_reason',
        ]));
    }
};
