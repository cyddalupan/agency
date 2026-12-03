<?php

namespace Tests\Unit;

use App\Http\Controllers\AgentReportController;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Cyd 2026-11-20: Gulf's payment sheet leaves Applicant blank and carries the
 * name at the head of the Particular. These are real strings from
 * agent payments-template.csv, not invented ones.
 */
class ApplicantNameFromParticularTest extends TestCase
{
    private function derive(string $particular): string
    {
        $method = new ReflectionMethod(AgentReportController::class, 'applicantNameFromParticular');
        $method->setAccessible(true);

        return $method->invoke(new AgentReportController(), $particular);
    }

    public function test_ftw_commission_suffix_yields_the_leading_name(): void
    {
        $this->assertSame('JOVELYN SISO', $this->derive('JOVELYN SISO PD FR. FTW COMM'));
    }

    public function test_dep_commission_suffix_yields_the_leading_name(): void
    {
        $this->assertSame('ALDEGRACE FERNANDO', $this->derive('ALDEGRACE FERNANDO PD FR. DEP COMM'));
    }

    public function test_suffix_without_the_comm_word_is_still_stripped(): void
    {
        $this->assertSame('JOVELYN SISO', $this->derive('JOVELYN SISO PD FR.'));
    }

    public function test_encoder_note_after_a_pipe_is_not_a_name(): void
    {
        $this->assertSame('', $this->derive('airjet | #8602'));
    }

    public function test_free_text_without_a_known_suffix_is_not_guessed(): void
    {
        $this->assertSame('', $this->derive('dabest learning center'));
    }

    public function test_empty_particular_yields_empty_name(): void
    {
        $this->assertSame('', $this->derive(''));
    }

    public function test_last_first_form_survives_the_suffix_strip(): void
    {
        $this->assertSame('DELA CRUZ, MARIA', $this->derive('DELA CRUZ, MARIA PD FR. DEP COMM'));
    }

    public function test_matching_is_case_insensitive_and_collapses_spaces(): void
    {
        $this->assertSame('MARY GRACE DAYONDON', $this->derive('MARY  GRACE DAYONDON  PD FR. FTW COMM'));
        $this->assertSame('Shella Mae Rabo', $this->derive('Shella Mae Rabo PD FR. DEP COMM'));
    }
}
