<?php

namespace Tests\Unit\Services;

use App\Jobs\SendEmailJob;
use App\Models\User;
use App\Services\MailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class MailServiceTrafficReminderTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_threshold_is_queued_once_per_reset_even_with_stale_models(): void
    {
        Bus::fake();
        $user = $this->makeUser();
        $stale = User::findOrFail($user->id);
        $service = new MailService();

        $this->assertTrue($service->remindTraffic($user));
        $this->assertFalse($service->remindTraffic($stale));
        $user->update(['u' => 100]);
        $this->assertTrue($service->remindTraffic($stale));
        $this->assertFalse($service->remindTraffic($user));
        Bus::assertDispatchedTimes(SendEmailJob::class, 2);
        Bus::assertDispatched(SendEmailJob::class, fn ($job) => $this->templateName($job) === 'remindTraffic');
        Bus::assertDispatched(SendEmailJob::class, fn ($job) => $this->templateName($job) === 'remindTrafficExhausted');
        $this->assertSame(0, (int) $user->fresh()->traffic_remind_80_reset_count);
        $this->assertSame(0, (int) $user->fresh()->traffic_remind_100_reset_count);

        $user->update(['u' => 80, 'reset_count' => 1]);
        $this->assertTrue($service->remindTraffic($stale));
        $user->update(['u' => 110]);
        $this->assertTrue($service->remindTraffic($stale));
        Bus::assertDispatchedTimes(SendEmailJob::class, 4);
    }

    public function test_exhausted_usage_skips_the_80_percent_notice(): void
    {
        Bus::fake();
        $user = $this->makeUser(['u' => 100]);

        $this->assertTrue((new MailService())->remindTraffic($user));
        $this->assertNull($user->fresh()->traffic_remind_80_reset_count);
        $this->assertSame(0, (int) $user->fresh()->traffic_remind_100_reset_count);
        Bus::assertDispatchedTimes(SendEmailJob::class, 1);
        Bus::assertDispatched(SendEmailJob::class, fn ($job) => $this->templateName($job) === 'remindTrafficExhausted');
    }

    public function test_disabled_and_below_threshold_users_are_not_queued(): void
    {
        Bus::fake();
        $user = $this->makeUser(['u' => 79]);
        $service = new MailService();

        $this->assertFalse($service->remindTraffic($user));
        $user->update(['u' => 80, 'remind_traffic' => 0]);
        $this->assertFalse($service->remindTraffic($user));
        Bus::assertNotDispatched(SendEmailJob::class);
    }

    public function test_expired_users_do_not_receive_either_traffic_notice(): void
    {
        Bus::fake();
        $user = $this->makeUser(['expired_at' => time() - 60]);
        $service = new MailService();

        $this->assertFalse($service->remindTraffic($user));
        $user->update(['u' => 100]);
        $this->assertFalse($service->remindTraffic($user));
        $this->assertNull($user->fresh()->traffic_remind_80_reset_count);
        $this->assertNull($user->fresh()->traffic_remind_100_reset_count);
        Bus::assertNotDispatched(SendEmailJob::class);
    }

    public function test_expiration_is_checked_against_the_current_user(): void
    {
        Bus::fake();
        $user = $this->makeUser(['expired_at' => time() + 3600]);
        $stale = User::findOrFail($user->id);
        $user->update(['expired_at' => time()]);

        $this->assertFalse((new MailService())->remindTraffic($stale));
        $this->assertNull($user->fresh()->traffic_remind_80_reset_count);
        Bus::assertNotDispatched(SendEmailJob::class);
    }

    public function test_unexpired_and_permanent_users_can_receive_traffic_notices(): void
    {
        Bus::fake();
        $user = $this->makeUser(['expired_at' => time() + 3600]);
        $service = new MailService();

        $this->assertTrue($service->remindTraffic($user));
        $user->update(['expired_at' => null, 'u' => 100]);
        $this->assertTrue($service->remindTraffic($user));
        Bus::assertDispatchedTimes(SendEmailJob::class, 2);
    }

    public function test_queue_failure_rolls_back_the_reminder_marker(): void
    {
        $user = $this->makeUser();
        Bus::shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('Queue unavailable'));

        try {
            (new MailService())->remindTraffic($user);
            $this->fail('Queue failure should propagate.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Queue unavailable', $exception->getMessage());
        }

        $this->assertNull($user->fresh()->traffic_remind_80_reset_count);
    }

    private function makeUser(array $overrides = []): User
    {
        return User::create(array_merge([
            'email' => 'traffic-reminder@example.com',
            'password' => 'password',
            'uuid' => '00000000-0000-0000-0000-000000000001',
            'token' => '0123456789abcdef0123456789abcdef',
            'transfer_enable' => 100,
            'u' => 80,
            'd' => 0,
            'banned' => 0,
            'remind_traffic' => 1,
            'expired_at' => null,
        ], $overrides));
    }

    private function templateName(SendEmailJob $job): string
    {
        $params = (new \ReflectionProperty($job, 'params'))->getValue($job);

        return $params['template_name'];
    }
}
