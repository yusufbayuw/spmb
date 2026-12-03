<?php

namespace Tests\Feature;

use App\Models\AdmissionTest;
use App\Models\Registration;
use App\Models\RegistrationOpening;
use App\Models\TestSession;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class TestBookingConcurrencyTest extends TestCase
{
    public function test_two_concurrent_requests_cannot_take_the_same_last_seat(): void
    {
        $this->assertConcurrentBookings(false);
    }

    public function test_disabled_reselection_rejects_one_of_two_concurrent_session_choices(): void
    {
        $this->assertConcurrentBookings(true);
    }

    private function assertConcurrentBookings(bool $sameRegistration): void
    {
        $database = tempnam(sys_get_temp_dir(), 'spmb-booking-');
        $barrier = $database.'.ready';
        $previous = config('database.default');
        $mysql = getenv('SPMB_MYSQL_BOOKING_RACE') === '1';
        $connection = $mysql
            ? config('database.connections.mysql')
            : ['driver' => 'sqlite', 'database' => $database, 'foreign_key_constraints' => true, 'busy_timeout' => 10000];

        // Cross-process fixtures must be committed. Only permit the MySQL
        // variant on the disposable GitHub Actions service database.
        if ($mysql) {
            $this->assertSame('true', getenv('GITHUB_ACTIONS'));
            $this->assertTrue(app()->environment('testing'));
            $this->assertSame('mysql', $previous);
            $this->assertSame('127.0.0.1', $connection['host']);
            $this->assertSame('spmb_test', $connection['database']);
            $this->assertEmpty($connection['url']);
        }

        config(['database.connections.booking_test' => $connection, 'database.default' => 'booking_test']);
        try {
            Artisan::call('migrate', ['--database' => 'booking_test', '--force' => true, '--no-interaction' => true]);
            $unit = Unit::create(['name' => 'Concurrent Test', 'code' => $sameRegistration ? 'RACE-CHOICE' : 'RACE-SEAT', 'is_active' => true]);
            $user = User::factory()->create(['is_active' => true]);
            $opening = RegistrationOpening::create(['unit_id' => $unit->id, 'academic_year' => '2026/2027', 'wave' => 'Test', 'status' => 'open']);
            $test = AdmissionTest::create(['unit_id' => $unit->id, 'name' => 'Race', 'is_active' => true, 'is_required' => true]);
            $session = TestSession::create(['admission_test_id' => $test->id, 'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHour(), 'booking_closes_at' => now()->addDays(2), 'location' => 'Test', 'capacity' => 1, 'status' => 'active']);
            $otherSession = null;
            if ($sameRegistration) {
                $unit->update(['allow_test_session_reselection' => false]);
                $otherSession = $session->replicate();
                $otherSession->location = 'Other session';
                $otherSession->save();
            }

            $ids = [];
            foreach ($sameRegistration ? ['3273010101010003'] : ['3273010101010001', '3273010101010002'] as $nik) {
                $ids[] = Registration::create(['user_id' => $user->id, 'unit_id' => $unit->id, 'registration_opening_id' => $opening->id, 'nik' => $nik, 'full_name' => 'Concurrent Test', 'gender' => 'L', 'birth_place' => 'Bandung', 'birth_date' => '2010-01-01', 'home_address' => 'Bandung', 'current_stage' => 'tests'])->id;
            }
            $code = <<<'CODE'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$connection = getenv('SPMB_MYSQL_BOOKING_RACE') === '1'
    ? config('database.connections.mysql')
    : ['driver' => 'sqlite', 'database' => getenv('BOOKING_TEST_DB'), 'foreign_key_constraints' => true, 'busy_timeout' => 10000];
config(['database.default' => 'booking_test', 'database.connections.booking_test' => $connection, 'queue.default' => 'sync', 'mail.default' => 'array']);
$registration = App\Models\Registration::findOrFail(getenv('BOOKING_TEST_REGISTRATION'));
$session = App\Models\TestSession::findOrFail(getenv('BOOKING_TEST_SESSION'));
$until = microtime(true) + 10;
while (! file_exists(getenv('BOOKING_TEST_BARRIER')) && microtime(true) < $until) { usleep(10000); }
try {
    app(App\Services\TestBookingService::class)->book($registration, $session, $registration->user);
    echo 'booked';
} catch (Illuminate\Validation\ValidationException $e) {
    echo data_get($e->errors(), 'session.0', 'unexpected-validation');
}
CODE;
            $processes = [];
            $requests = $sameRegistration
                ? [[$ids[0], $session->id], [$ids[0], $otherSession->id]]
                : [[$ids[0], $session->id], [$ids[1], $session->id]];
            foreach ($requests as [$id, $sessionId]) {
                $process = new Process([PHP_BINARY, '-r', $code], base_path(), ['BOOKING_TEST_DB' => $database, 'BOOKING_TEST_REGISTRATION' => (string) $id, 'BOOKING_TEST_SESSION' => (string) $sessionId, 'BOOKING_TEST_BARRIER' => $barrier]);
                $process->setTimeout(25);
                $process->start();
                $processes[] = $process;
            }
            touch($barrier);
            $outcomes = [];
            foreach ($processes as $process) {
                $this->assertSame(0, $process->wait(), $process->getErrorOutput());
                $outcomes[] = $process->getOutput();
            }
            sort($outcomes);
            $rejected = $sameRegistration
                ? 'Pilihan sesi tes sudah terkunci. Hubungi TU unit untuk perubahan jadwal.'
                : 'Kuota sesi sudah penuh. Kursi lama tetap tersimpan.';
            $this->assertSame([$rejected, 'booked'], $outcomes);
            if ($sameRegistration) {
                $this->assertSame(1, $session->bookings()->count() + $otherSession->bookings()->count());
                $this->assertDatabaseHas('test_bookings', [
                    'registration_id' => $ids[0],
                    'admission_test_id' => $test->id,
                    'revision' => 1,
                ]);
            } else {
                $this->assertSame(1, $session->bookings()->count());
            }
        } finally {
            DB::purge('booking_test');
            config(['database.default' => $previous]);
            foreach ([$database, $database.'-wal', $database.'-shm', $barrier] as $path) {
                if (file_exists($path)) {
                    unlink($path);
                }
            }
        }
    }
}
