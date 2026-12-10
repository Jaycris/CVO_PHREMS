<?php

namespace Tests\Feature;

use App\Services\Crm\CrmClient;
use App\Services\Crm\CrmUnavailable;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What a rejected CRM call says on the screen.
 *
 * A commission run that stops on one agent with "HTTP 422" is a dead end: the
 * reason is in the server log, and the person who can fix it — whoever keeps
 * that agent's record in the CRM — has no log to read. The CRM's own words
 * have to travel as far as the row that failed.
 */
class CrmRejectionMessageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.crm.base_url' => 'https://crm.example.test',
            'services.crm.token' => 'test-token',
        ]);
    }

    protected function fetchAfter(array|string $body, int $status): CrmUnavailable
    {
        Http::fake(['*' => Http::response($body, $status)]);

        try {
            app(CrmClient::class)->get('/api/hris/commission-slip', ['agent' => 'EMP-8522']);
        } catch (CrmUnavailable $e) {
            return $e;
        }

        $this->fail('The client accepted a failed response.');
    }

    #[Test]
    public function a_validation_failure_names_the_field_the_crm_objected_to(): void
    {
        $e = $this->fetchAfter([
            'message' => 'The given data was invalid.',
            'errors' => ['agent' => ['The selected agent is not a commission agent.']],
        ], 422);

        $this->assertSame(422, $e->status);
        $this->assertStringContainsString('The selected agent is not a commission agent.', $e->getMessage());
    }

    #[Test]
    public function the_field_error_is_preferred_over_the_summary_line(): void
    {
        // "The given data was invalid" is the half that says nothing.
        $e = $this->fetchAfter([
            'message' => 'The given data was invalid.',
            'errors' => ['hris_employee_id' => ['This agent has no HRIS employee ID linked.']],
        ], 422);

        $this->assertStringNotContainsString('The given data was invalid', $e->getMessage());
        $this->assertStringContainsString('no HRIS employee ID linked', $e->getMessage());
    }

    #[Test]
    public function every_field_error_is_reported_not_only_the_first(): void
    {
        $e = $this->fetchAfter([
            'errors' => [
                'from' => ['The from field is required.'],
                'to' => ['The to field is required.'],
            ],
        ], 422);

        $this->assertStringContainsString('The from field is required.', $e->getMessage());
        $this->assertStringContainsString('The to field is required.', $e->getMessage());
    }

    #[Test]
    public function a_plain_message_is_used_when_there_are_no_field_errors(): void
    {
        $e = $this->fetchAfter(['message' => 'Commission for this month is already released.'], 422);

        $this->assertStringContainsString('Commission for this month is already released.', $e->getMessage());
    }

    #[Test]
    public function a_body_that_is_not_json_falls_back_to_the_bare_code(): void
    {
        // An HTML error page must not be pasted onto somebody's screen.
        $e = $this->fetchAfter('<html><body>Bad Request</body></html>', 400);

        $this->assertSame('The CRM rejected the request (HTTP 400).', $e->getMessage());
    }

    #[Test]
    public function an_empty_body_falls_back_to_the_bare_code(): void
    {
        $e = $this->fetchAfter('', 422);

        $this->assertSame('The CRM rejected the request (HTTP 422).', $e->getMessage());
    }

    #[Test]
    public function an_essay_is_cut_short(): void
    {
        $e = $this->fetchAfter(['message' => str_repeat('very long explanation ', 50)], 422);

        $this->assertLessThan(260, strlen($e->getMessage()));
    }

    /*
     * The three below already said something a person can act on, and a CRM
     * that volunteers "Unauthenticated." must not replace "check
     * CRM_HRIS_API_TOKEN" with it. One per test: Http::fake() adds to the stub
     * list rather than replacing it, so faking twice in one test serves the
     * first answer both times.
     */

    #[Test]
    public function a_refused_token_still_says_to_check_the_token(): void
    {
        $this->assertSame(
            'The CRM refused this app\'s token. Ask IT to check CRM_HRIS_API_TOKEN.',
            $this->fetchAfter(['message' => 'Unauthenticated.'], 401)->getMessage(),
        );
    }

    #[Test]
    public function a_missing_record_still_says_there_is_no_record(): void
    {
        $this->assertSame(
            'The CRM has no commission record for this agent and month.',
            $this->fetchAfter(['message' => 'Not Found'], 404)->getMessage(),
        );
    }

    #[Test]
    public function a_crm_error_still_says_to_try_again(): void
    {
        $this->assertSame(
            'The CRM had an error answering. Try again shortly.',
            $this->fetchAfter(['message' => 'Server Error'], 500)->getMessage(),
        );
    }
}
