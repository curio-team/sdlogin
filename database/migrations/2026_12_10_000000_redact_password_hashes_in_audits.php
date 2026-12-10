<?php

use App\Auditing\SecretRedactor;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Before password hashes were redacted in audits, User audits stored them in plain view of admins. This replaces
 * those stored hashes with the redaction marker, keeping the record that the password changed.
 */
return new class () extends Migration {
    public function up(): void
    {
        $connection = config('audit.drivers.database.connection', config('database.default'));
        $table = config('audit.drivers.database.table', 'audits');

        DB::connection($connection)
            ->table($table)
            ->where('auditable_type', (new User())->getMorphClass())
            ->where(function ($query) {
                $query->where('old_values', 'like', '%"password"%')
                    ->orWhere('new_values', 'like', '%"password"%');
            })
            ->orderBy('id')
            ->chunkById(500, function ($audits) use ($connection, $table) {
                foreach ($audits as $audit) {
                    $changes = [];

                    foreach (['old_values', 'new_values'] as $column) {
                        $values = json_decode($audit->$column ?? '', true);

                        if (is_array($values) && array_key_exists('password', $values)) {
                            $values['password'] = SecretRedactor::REDACTED;
                            $changes[$column] = json_encode($values);
                        }
                    }

                    if ($changes !== []) {
                        DB::connection($connection)->table($table)->where('id', $audit->id)->update($changes);
                    }
                }
            });
    }

    public function down(): void
    {
        // The original hashes are gone; there is nothing to restore.
    }
};
