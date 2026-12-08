<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Accounts created before confirmation existed already belong to customers
     * who have been using the shop. New registrations stay unconfirmed until
     * they open the link sent to their inbox.
     */
    public function up(): void
    {
        DB::table('users')->whereNull('email_verified_at')->update([
            'email_verified_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Confirmation timestamps are not reversible without unlocking checkout
        // for every customer who registered before this change.
    }
};
