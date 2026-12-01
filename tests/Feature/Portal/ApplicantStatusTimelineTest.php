<?php

namespace Tests\Feature\Portal;

use App\Models\Applicant;
use App\Models\ApplicantLog;
use App\Models\Agency;
use App\Models\StatusCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ApplicantStatusTimelineTest extends TestCase
{
    use RefreshDatabase;

    private Agency $agency;
    private Applicant $applicant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agency = Agency::factory()->create();

        $this->applicant = Applicant::factory()->create([
            'agency_id' => $this->agency->id,
        ]);
    }

    #[Test]
    public function dashboard_shows_status_timeline_section(): void
    {
        ApplicantLog::create([
            'agency_id'     => $this->agency->id,
            'applicant_id'  => $this->applicant->id,
            'user_id'       => null,
            'old_status'    => null,
            'new_status'    => 0,
            'notes'         => 'Application submitted',
        ]);

        $response = $this->actingAs($this->applicant, 'applicant')
            ->get(route('portal.dashboard'));

        $response->assertOk();
        $response->assertSee('Status History');
        $response->assertSee('Application submitted');
        $response->assertSee('0');   // new_status is an int column; 0 is the unset/first code
    }

    #[Test]
    public function status_logs_are_in_reverse_chronological_order(): void
    {
        ApplicantLog::query()->where('applicant_id', $this->applicant->id)->delete();

        $first = ApplicantLog::create([
            'agency_id'     => $this->agency->id,
            'applicant_id'  => $this->applicant->id,
            'user_id'       => null,
            'new_status'    => 1111,
        ]);
        $first->created_at = now()->subDays(3);
        $first->save();

        $second = ApplicantLog::create([
            'agency_id'     => $this->agency->id,
            'applicant_id'  => $this->applicant->id,
            'user_id'       => null,
            'new_status'    => 2222,
        ]);
        $second->created_at = now()->subDay();
        $second->save();

        $third = ApplicantLog::create([
            'agency_id'     => $this->agency->id,
            'applicant_id'  => $this->applicant->id,
            'user_id'       => null,
            'new_status'    => 3333,
        ]);
        $third->created_at = now();
        $third->save();

        $response = $this->actingAs($this->applicant, 'applicant')
            ->get(route('portal.dashboard'));

        $response->assertOk();
        $response->assertSeeInOrder(['3333', '2222', '1111']);
    }

    #[Test]
    public function timeline_shows_only_current_applicant_logs(): void
    {
        ApplicantLog::query()->where('applicant_id', $this->applicant->id)->delete();

        ApplicantLog::create([
            'agency_id'     => $this->agency->id,
            'applicant_id'  => $this->applicant->id,
            'user_id'       => null,
            'new_status'    => 4444,
        ]);

        $otherApplicant = Applicant::factory()->create([
            'agency_id' => $this->agency->id,
        ]);
        ApplicantLog::create([
            'agency_id'     => $this->agency->id,
            'applicant_id'  => $otherApplicant->id,
            'user_id'       => null,
            'new_status'    => 9999,
        ]);

        $response = $this->actingAs($this->applicant, 'applicant')
            ->get(route('portal.dashboard'));

        $response->assertOk();
        $response->assertSee('4444');
        $response->assertDontSee('9999');
    }

    #[Test]
    public function timeline_handles_empty_logs_gracefully(): void
    {
        ApplicantLog::query()->where('applicant_id', $this->applicant->id)->delete();

        $response = $this->actingAs($this->applicant, 'applicant')
            ->get(route('portal.dashboard'));

        $response->assertOk();
        $response->assertSee('Status History');
    }
}
