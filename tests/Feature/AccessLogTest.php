<?php

use App\Enums\AccessAction;
use App\Enums\Role;
use App\Exceptions\AppendOnlyViolation;
use App\Models\AccessLog;
use App\Services\AccessLogger;
use App\Services\AccessLogVerifier;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(fn () => seedClinic());

function writeLogRows(int $count = 3): void
{
    $logger = app(AccessLogger::class);
    foreach (range(1, $count) as $i) {
        $logger->log(AccessAction::VIEW, 'Owner', (string) Str::ulid(), details: ['n' => $i]);
    }
}

it('chains each row to the one before it', function () {
    writeLogRows(3);

    $rows = AccessLog::query()->orderBy('seq')->get();

    expect($rows->pluck('seq')->all())->toBe([1, 2, 3])
        ->and($rows[0]->previous_hash)->toBe(AccessLogger::GENESIS_HASH)
        ->and($rows[1]->previous_hash)->toBe($rows[0]->row_hash)
        ->and($rows[2]->previous_hash)->toBe($rows[1]->row_hash);

    expect(app(AccessLogVerifier::class)->verify()['problems'])->toBe([]);
    $this->artisan('accesslog:verify')->assertSuccessful();
});

it('blocks UPDATE in the database with a trigger', function () {
    writeLogRows(1);

    expect(fn () => DB::table('access_logs')->update(['action' => 'DELETE']))
        ->toThrow(QueryException::class, 'append-only');
});

it('blocks DELETE in the database with a trigger', function () {
    writeLogRows(1);

    expect(fn () => DB::table('access_logs')->delete())
        ->toThrow(QueryException::class, 'append-only');
});

it('refuses updates and deletes through the model', function () {
    writeLogRows(1);
    $row = AccessLog::query()->firstOrFail();

    expect(fn () => $row->update(['action' => AccessAction::DELETE]))->toThrow(AppendOnlyViolation::class);
    expect(fn () => $row->delete())->toThrow(AppendOnlyViolation::class);
});

it('also protects visit addenda and the controlled drug log', function (string $table) {
    $triggers = collect(DB::select('SHOW TRIGGERS'))->pluck('Trigger')->all();
    expect($triggers)->toContain("{$table}_no_update", "{$table}_no_delete");
})->with(['visit_addenda', 'controlled_drug_logs']);

it('detects a row forged outside the app', function () {
    writeLogRows(2);

    // A forged row inserted straight into the table (inserts are not blocked).
    DB::table('access_logs')->insert([
        'id' => (string) Str::ulid(), 'seq' => 3, 'user_id' => null, 'role' => null,
        'action' => 'VIEW', 'entity_type' => 'Owner', 'entity_id' => 'x', 'owner_id' => null,
        'at' => now()->format('Y-m-d H:i:s.u'), 'ip_address' => null, 'user_agent' => null,
        'details' => null, 'previous_hash' => str_repeat('a', 64), 'row_hash' => str_repeat('b', 64),
    ]);

    $problems = app(AccessLogVerifier::class)->verify()['problems'];

    expect($problems)->not->toBe([]);
    $this->artisan('accesslog:verify')->assertFailed();
});

it('would detect an edited row on a host without triggers', function () {
    writeLogRows(2);

    // Read a stored row exactly as the verifier does, then change one field.
    $row = (array) DB::table('access_logs')->where('seq', 2)->first();
    expect(AccessLogger::hashRow($row))->toBe($row['row_hash']);

    foreach (['entity_type' => 'Pet', 'user_id' => (string) Str::ulid(), 'details' => '{"n":99}', 'at' => '2020-01-01 00:00:00.000000'] as $field => $value) {
        $edited = [$field => $value] + $row;
        expect(AccessLogger::hashRow($edited))->not->toBe($row['row_hash']);
    }
});

it('detects rows removed from the end of the chain', function () {
    writeLogRows(3);

    // The head remembers 5 rows but only 3 remain: rows 4 and 5 were removed.
    DB::table('access_log_heads')->where('id', 1)->update(['last_seq' => 5]);

    expect(app(AccessLogVerifier::class)->verify()['problems'])->not->toBe([]);
});

it('records the user, role and owner of an access', function () {
    $vet = staff(Role::VET);
    $this->actingAs($vet);

    $ownerId = (string) Str::ulid();
    app(AccessLogger::class)->log(AccessAction::VIEW, 'Owner', $ownerId, ownerId: $ownerId);

    $row = AccessLog::query()->where('action', AccessAction::VIEW)->firstOrFail();
    expect($row->user_id)->toBe($vet->id)
        ->and($row->role)->toBe(Role::VET)
        ->and($row->owner_id)->toBe($ownerId)
        ->and($row->ip_address)->toBe('127.0.0.1');
});

it('lets admins filter the access log', function () {
    $admin = staff(Role::ADMIN);
    $this->actingAs($admin);
    writeLogRows(2);

    Livewire::test('pages::admin.access-log')
        ->set('action', 'VIEW')
        ->assertSee('Owner')
        ->set('action', 'PRINT')
        ->assertSee(__('vet.access_log.empty'));
});

it('exports the access log to CSV and logs the export', function () {
    $admin = staff(Role::ADMIN);
    writeLogRows(2);

    $response = $this->actingAs($admin)->get(route('admin.access-log.export', ['action' => 'VIEW']));

    $response->assertOk();
    $csv = $response->streamedContent();
    expect($csv)->toContain('seq,at,user,role,action')
        ->and(substr_count(trim($csv), "\n"))->toBe(2); // header + 2 VIEW rows

    expect(AccessLog::query()->where('action', AccessAction::EXPORT)->where('user_id', $admin->id)->exists())->toBeTrue();
});
