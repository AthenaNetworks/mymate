<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Public "contact sales" form - no auth, validated, emails + logs the lead. Part of the sales
 * demo only: on a real monitoring instance the endpoint does not exist (404), so nobody can use
 * a customer's install to send mail or fill its log.
 */
class ContactTest extends TestCase
{
    use RefreshDatabase;

    private const LEAD = [
        'name' => 'Jane Doe',
        'email' => 'jane@acme.test',
        'company' => 'Acme',
        'message' => 'We have ~400 devices - interested.',
    ];

    public function test_anonymous_visitor_can_submit_a_lead_on_the_demo(): void
    {
        Mail::fake(); // don't actually deliver
        config(['mymate.demo.enabled' => true, 'mymate.demo.contact_to' => 'sales@example.test']);

        $this->postJson('/api/contact', self::LEAD)->assertOk()->assertJson(['ok' => true]);
    }

    public function test_it_validates_required_fields(): void
    {
        config(['mymate.demo.enabled' => true]);

        $this->postJson('/api/contact', ['name' => 'x'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'message']);
    }

    public function test_it_still_succeeds_when_no_delivery_address_is_configured(): void
    {
        Mail::fake();
        config(['mymate.demo.enabled' => true, 'mymate.demo.contact_to' => '']);

        $this->postJson('/api/contact', [
            'name' => 'Jane', 'email' => 'jane@acme.test', 'message' => 'Hi',
        ])->assertOk();

        Mail::assertNothingSent(); // logged only
    }

    public function test_the_form_does_not_exist_outside_demo_mode(): void
    {
        // A real instance: demo mode off (the default), mail configured as the customer has it.
        config(['mymate.demo.enabled' => false, 'mymate.demo.contact_to' => 'sales@example.test', 'mail.default' => 'array']);
        Log::spy();

        $this->postJson('/api/contact', self::LEAD)->assertNotFound();

        // Nothing went out through the customer's mailer, and nothing the caller typed was logged.
        $this->assertCount(0, app('mailer')->getSymfonyTransport()->messages());
        Log::shouldNotHaveReceived('info');
        Log::shouldNotHaveReceived('warning');
    }

    public function test_outside_demo_mode_even_an_invalid_submission_is_a_404(): void
    {
        // Not a 422: the endpoint gives nothing away about itself when it is switched off.
        config(['mymate.demo.enabled' => false]);

        $this->postJson('/api/contact', ['name' => 'x'])->assertNotFound();
    }
}
