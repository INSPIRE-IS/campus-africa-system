<?php

namespace Tests\Feature;

use App\Http\Middleware\MetricsRequestTiming;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LegacyDocumentPreviewAuthorizationTest extends TestCase
{
    private const URL = '/documents/view-document/1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(MetricsRequestTiming::class);
        config(['database.default' => 'preview_test', 'database.connections.preview_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]]);

        // Route fixtures are isolated from the configured application database.
        $tables = [
            'user_files' => ['userUid', 'year', 'fileId', 'fileUrl', 'deleted_at'],
            'students_info' => ['userUid', 'year', 'bookingId', 'rob_60_cancelled', 'deleted_at'],
            'bookings_data' => ['userId', 'year', 'property', 'deleted_at'],
            'property_permission' => ['userUid', 'property'],
            'property' => ['residence', 'deleted_at'],
            'online_payment' => ['userUid', 'created_at'],
            'lookups' => [],
            'users' => ['deleted_at'],
        ];
        foreach ($tables as $name => $columns) {
            Schema::create($name, function (Blueprint $table) use ($columns) {
                $table->increments('id');
                foreach ($columns as $column) {
                    $table->string($column)->nullable();
                }
            });
        }
        DB::table('user_files')->insert([
            'id' => 1, 'userUid' => 21, 'year' => 2027, 'fileId' => 'other_test', 'fileUrl' => 'files/test.pdf',
        ]);
        DB::table('students_info')->insert(['userUid' => 21, 'year' => 2027, 'bookingId' => 1, 'rob_60_cancelled' => 1]);
        DB::table('bookings_data')->insert(['id' => 1, 'userId' => 21, 'year' => 2027, 'property' => 10]);
        DB::table('property')->insert(['id' => 10, 'residence' => 'Test residence']);
    }

    public function test_guest_must_sign_in(): void
    {
        $this->get(self::URL)->assertRedirect('/login');
    }

    public function test_student_cannot_view_someone_elses_file(): void
    {
        $this->actingAs($this->viewer(22, 0))->get(self::URL)->assertForbidden();
    }

    public function test_owner_can_still_view_their_file(): void
    {
        $this->actingAs($this->viewer(21, 0))->get(self::URL)
            ->assertOk()->assertViewIs('application.document.view_document');
    }

    public function test_staff_with_the_correct_residence_can_still_preview(): void
    {
        DB::table('property_permission')->insert(['userUid' => 31, 'property' => 10]);
        $this->actingAs($this->viewer(31, 1))->get(self::URL)
            ->assertOk()->assertViewIs('application.document.view_document');
    }

    public function test_staff_outside_the_residence_cannot_view_even_a_cancelled_application(): void
    {
        DB::table('property_permission')->insert(['userUid' => 31, 'property' => 9]);
        $this->actingAs($this->viewer(31, 1))->get(self::URL)->assertForbidden();
    }

    public function test_session_year_cannot_grant_access_to_a_document_from_another_residence(): void
    {
        DB::table('property_permission')->insert(['userUid' => 31, 'property' => 9]);
        DB::table('bookings_data')->insert(['userId' => 21, 'year' => 2026, 'property' => 9]);
        $this->actingAs($this->viewer(31, 1))->withSession(['year' => '2026'])
            ->get(self::URL)->assertForbidden();
    }

    public function test_staff_cannot_preview_a_yearless_document_after_a_residence_move(): void
    {
        DB::table('user_files')->where('id', 1)->update(['year' => null]);
        DB::table('bookings_data')->insert(['userId' => 21, 'year' => 2026, 'property' => 9]);
        DB::table('property_permission')->insert(['userUid' => 31, 'property' => 10]);
        $this->actingAs($this->viewer(31, 1))->withSession(['year' => '2027'])
            ->get(self::URL)->assertForbidden();
    }

    private function viewer(int $id, int $role): User
    {
        return (new User())->forceFill(['id' => $id, 'userRole' => $role]);
    }
}
