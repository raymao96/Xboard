<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Http\Controllers\V2\Admin\TicketController as AdminTicketController;
use App\Models\Ticket;
use App\Models\TicketAttachment;
use App\Models\TicketMessage;
use App\Models\User;
use App\Services\TicketService;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TicketAttachmentTest extends TestCase
{
    use RefreshDatabase;

    private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC';
    private const JPG_BASE64 = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/2wBDAQkJCQwLDBgNDRgyIRwhMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjL/wAARCAABAAEDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLWt7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwDi6KKK+ZP3E//Z';
    private const GIF_BASE64 = 'R0lGODdhAQABAIEAAP8AAAAAAAAAAAAAACwAAAAAAQABAAAIBAABBAQAOw==';
    private const WEBP_BASE64 = 'UklGRjwAAABXRUJQVlA4IDAAAADQAQCdASoBAAEAAUAmJaACdLoB+AADsAD+8ut//NgVzXPv9//S4P0uD9Lg/9KQAAA=';

    /** @var array<int, string> */
    private array $tempFiles = [];

    public function createApplication()
    {
        $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        $app->afterBootstrapping(LoadConfiguration::class, function ($app) {
            $app['config']->set([
                'database.default' => 'sqlite',
                'database.connections.sqlite.database' => ':memory:',
                'cache.default' => 'array',
                'session.driver' => 'array',
                'queue.default' => 'sync',
                'app.key' => 'base64:' . base64_encode(str_repeat('a', 32)),
            ]);
        });
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->tempFiles = [];
        parent::tearDown();
    }

    private function user(string $email = 'customer@example.test', bool $admin = false): User
    {
        $id = DB::table('v2_user')->insertGetId([
            'email' => $email,
            'password' => 'test',
            'token' => bin2hex(random_bytes(16)),
            'uuid' => (string) Str::uuid(),
            'is_admin' => $admin,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        return User::findOrFail($id);
    }

    private function ticket(User $user, int $status = Ticket::STATUS_OPENING, string $message = 'Initial message'): Ticket
    {
        $ticket = Ticket::create([
            'user_id' => $user->id,
            'subject' => 'Attachment test ticket',
            'level' => 1,
            'status' => $status,
            'reply_status' => Ticket::REPLY_STATUS_WAITING,
            'last_reply_user_id' => $user->id,
        ]);

        TicketMessage::create([
            'ticket_id' => $ticket->id,
            'user_id' => $user->id,
            'message' => $message,
        ]);

        return $ticket;
    }

    private function makeUploadedFile(string $name, string $content, string $clientMime): UploadedFile
    {
        $tmpPath = tempnam(sys_get_temp_dir(), 'xb_ticket_att_');
        $this->assertNotFalse($tmpPath);
        file_put_contents($tmpPath, $content);
        $this->tempFiles[] = $tmpPath;

        return new UploadedFile($tmpPath, $name, $clientMime, null, true);
    }

    private function pngFile(string $name = 'sample.png', int $extraBytes = 0): UploadedFile
    {
        $content = base64_decode(self::PNG_BASE64, true);
        if ($extraBytes > 0) {
            $content .= str_repeat("\0", $extraBytes);
        }

        return $this->makeUploadedFile($name, $content, 'image/png');
    }

    private function jpgFile(string $name = 'sample.jpg'): UploadedFile
    {
        return $this->makeUploadedFile($name, base64_decode(self::JPG_BASE64, true), 'image/jpeg');
    }

    private function seedAttachment(Ticket $ticket, TicketMessage $message, ?int $prunedAt = null, string $ext = 'png'): TicketAttachment
    {
        $path = 'ticket_attachments/' . date('Y/m') . '/' . Str::uuid() . '.' . $ext;
        $content = $ext === 'png'
            ? base64_decode(self::PNG_BASE64, true)
            : base64_decode(self::JPG_BASE64, true);

        if ($prunedAt === null) {
            Storage::disk('local')->put($path, $content);
        }

        return TicketAttachment::create([
            'ticket_id' => $ticket->id,
            'ticket_message_id' => $message->id,
            'user_id' => $ticket->user_id,
            'original_name' => 'seed.' . $ext,
            'storage_path' => $path,
            'mime_type' => $ext === 'png' ? 'image/png' : 'image/jpeg',
            'size' => strlen($content),
            'pruned_at' => $prunedAt,
        ]);
    }

    public function test_create_ticket_with_three_valid_images_stores_privately(): void
    {
        $user = $this->user();
        Sanctum::actingAs($user);

        $response = $this->post('/api/v1/user/ticket/save', [
            'subject' => 'Need help with login',
            'level' => 1,
            'message' => 'Attached 3 screenshots',
            'attachments' => [
                $this->jpgFile('one.jpg'),
                $this->jpgFile('two.jpeg'),
                $this->pngFile('three.png'),
            ],
        ], ['Accept' => 'application/json']);

        $response->assertOk()->assertJsonPath('data', true);

        $attachments = TicketAttachment::orderBy('id')->get();
        $this->assertCount(3, $attachments);

        foreach ($attachments as $attachment) {
            $this->assertMatchesRegularExpression('#^ticket_attachments/\d{4}/\d{2}/[0-9a-f-]+\.(jpg|jpeg|png)$#', $attachment->storage_path);
            $this->assertTrue(Storage::disk('local')->exists($attachment->storage_path));
            $this->assertFalse(str_contains($attachment->storage_path, 'public/'));
        }

        $ticket = Ticket::firstOrFail();
        $fetchResponse = $this->getJson('/api/v1/user/ticket/fetch?id=' . $ticket->id);
        $fetchResponse->assertOk();
        $payloadAttachments = $fetchResponse->json('data.message.0.attachments');

        $this->assertCount(3, $payloadAttachments);
        foreach ($payloadAttachments as $idx => $item) {
            $this->assertSame(['id', 'name', 'mime_type', 'size', 'expired', 'url'], array_keys($item));
            $this->assertSame($attachments[$idx]->id, $item['id']);
            $this->assertFalse($item['expired']);
            $this->assertStringStartsWith('/api/v1/ticket/attachment/' . $item['id'] . '?', $item['url']);
        }
    }

    public function test_reply_supports_images_only_and_rejects_empty_without_images(): void
    {
        $user = $this->user();
        $ticket = $this->ticket($user);
        Sanctum::actingAs($user);

        $emptyReply = $this->post('/api/v1/user/ticket/reply', [
            'id' => $ticket->id,
            'message' => '',
        ], ['Accept' => 'application/json']);
        $emptyReply->assertStatus(400);

        $imageOnlyReply = $this->post('/api/v1/user/ticket/reply', [
            'id' => $ticket->id,
            'message' => '',
            'attachments' => [$this->pngFile('only-image.png')],
        ], ['Accept' => 'application/json']);
        $imageOnlyReply->assertOk()->assertJsonPath('data', true);

        $latestMessage = TicketMessage::orderByDesc('id')->firstOrFail();
        $this->assertSame('', $latestMessage->message);
        $this->assertCount(1, $latestMessage->attachments);

        $legacySingleField = $this->post('/api/v1/user/ticket/reply', [
            'id' => $ticket->id,
            'message' => 'Legacy single field',
            'attachment' => $this->jpgFile('legacy.jpg'),
        ], ['Accept' => 'application/json']);
        $legacySingleField->assertOk()->assertJsonPath('data', true);
        $this->assertSame(2, TicketAttachment::count());
    }

    public function test_plain_text_ticket_save_and_reply_remain_compatible(): void
    {
        $user = $this->user();
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/user/ticket/save', [
            'subject' => 'Plain text ticket',
            'level' => 0,
            'message' => 'No image here',
        ])->assertOk();

        $ticket = Ticket::firstOrFail();
        $this->postJson('/api/v1/user/ticket/reply', [
            'id' => $ticket->id,
            'message' => 'Plain text follow-up',
        ])->assertOk();

        $fetch = $this->getJson('/api/v1/user/ticket/fetch?id=' . $ticket->id)->assertOk();
        $this->assertSame([], $fetch->json('data.message.0.attachments'));
        $this->assertSame([], $fetch->json('data.message.1.attachments'));
    }

    public function test_rejects_more_than_three_images_in_single_request(): void
    {
        $user = $this->user();
        Sanctum::actingAs($user);

        $fourFiles = [
            $this->pngFile('1.png'),
            $this->pngFile('2.png'),
            $this->pngFile('3.png'),
            $this->pngFile('4.png'),
        ];

        $this->post('/api/v1/user/ticket/save', [
            'subject' => 'Too many images',
            'level' => 1,
            'message' => '4 images',
            'attachments' => $fourFiles,
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $this->post('/api/v1/user/ticket/save', [
            'subject' => 'Mixed bypass attempt',
            'level' => 1,
            'message' => '3 + 1 images',
            'attachments' => [
                $this->pngFile('a.png'),
                $this->pngFile('b.png'),
                $this->pngFile('c.png'),
            ],
            'attachment' => $this->pngFile('d.png'),
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $this->assertSame(0, TicketAttachment::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_rejects_single_and_combined_files_over_ten_megabytes(): void
    {
        $user = $this->user();
        Sanctum::actingAs($user);

        $this->post('/api/v1/user/ticket/save', [
            'subject' => 'Oversized single image',
            'level' => 1,
            'message' => 'Single > 10MB',
            'attachments' => [$this->pngFile('big.png', 10 * 1024 * 1024 + 100)],
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $this->post('/api/v1/user/ticket/save', [
            'subject' => 'Oversized combined images',
            'level' => 1,
            'message' => 'Combined > 10MB',
            'attachments' => [
                $this->pngFile('part1.png', 6 * 1024 * 1024),
                $this->pngFile('part2.png', 6 * 1024 * 1024),
            ],
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $this->assertSame(0, TicketAttachment::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_rejects_ticket_exceeding_fifteen_cumulative_attachments(): void
    {
        $user = $this->user();
        $ticket = $this->ticket($user);
        $message = TicketMessage::where('ticket_id', $ticket->id)->firstOrFail();

        for ($i = 0; $i < 14; $i++) {
            $this->seedAttachment($ticket, $message);
        }

        Sanctum::actingAs($user);

        $this->post('/api/v1/user/ticket/reply', [
            'id' => $ticket->id,
            'message' => '15th attachment allowed',
            'attachments' => [$this->pngFile('fifteenth.png')],
        ], ['Accept' => 'application/json'])->assertOk();

        $this->assertSame(15, TicketAttachment::where('ticket_id', $ticket->id)->count());

        $this->post('/api/v1/user/ticket/reply', [
            'id' => $ticket->id,
            'message' => '16th attachment rejected',
            'attachments' => [$this->pngFile('sixteenth.png')],
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $this->assertSame(15, TicketAttachment::where('ticket_id', $ticket->id)->count());
    }

    public function test_rejects_disallowed_formats_and_spoofed_files(): void
    {
        $user = $this->user();
        Sanctum::actingAs($user);

        $badFiles = [
            $this->makeUploadedFile('anim.webp', base64_decode(self::WEBP_BASE64, true), 'image/webp'),
            $this->makeUploadedFile('anim.gif', base64_decode(self::GIF_BASE64, true), 'image/gif'),
            $this->makeUploadedFile('vector.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'image/svg+xml'),
            $this->makeUploadedFile('shell.jpg', "<?php echo 'hacked'; ?>", 'image/jpeg'),
            $this->makeUploadedFile('mismatch.jpg', base64_decode(self::PNG_BASE64, true), 'image/jpeg'),
        ];

        $ticketService = app(TicketService::class);
        foreach ($badFiles as $badFile) {
            try {
                $ticketService->createTicket($user->id, 'Invalid file', 1, 'Should fail', [$badFile]);
                $this->fail('Expected ApiException for disallowed file: ' . $badFile->getClientOriginalName());
            } catch (ApiException $e) {
                $this->assertSame(422, $e->getCode());
            }
        }

        $this->assertSame(0, TicketAttachment::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_filename_sanitization_and_length_truncation(): void
    {
        $user = $this->user();
        $longName = str_repeat('a', 150) . '.png';

        $ticketService = app(TicketService::class);
        $ticket = $ticketService->createTicket($user->id, 'Sanitize test', 1, 'Body', [
            $this->pngFile("../../evil\r\nname.png"),
            $this->pngFile($longName),
        ]);

        $attachments = TicketAttachment::where('ticket_id', $ticket->id)->orderBy('id')->get();
        $this->assertSame('evilname.png', $attachments[0]->original_name);
        $this->assertLessThanOrEqual(120, mb_strlen($attachments[1]->original_name, 'UTF-8'));
        $this->assertStringEndsWith('.png', $attachments[1]->original_name);
    }

    public function test_signed_url_streams_image_with_security_headers_and_rejects_invalid_signatures(): void
    {
        $user = $this->user();
        $ticket = $this->ticket($user);
        $message = TicketMessage::where('ticket_id', $ticket->id)->firstOrFail();
        $attachment = $this->seedAttachment($ticket, $message);

        $payload = $attachment->toAttachmentPayload();
        $this->assertNotNull($payload['url']);

        $response = $this->get($payload['url']);
        $response->assertOk();
        $response->assertHeader('Content-Type', 'image/png');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('max-age=1800', $cacheControl);
        $disposition = (string) $response->headers->get('Content-Disposition');
        $this->assertStringStartsWith('inline', $disposition);

        // Tampered signature -> 403
        $this->get($payload['url'] . 'tampered')->assertStatus(403);

        // Expired signature -> 403
        $expiredUrl = URL::temporarySignedRoute(
            'ticket.attachment.show',
            now()->subMinutes(5),
            ['id' => $attachment->id],
            false
        );
        $this->get($expiredUrl)->assertStatus(403);

        // Missing file -> 404
        Storage::disk('local')->delete($attachment->storage_path);
        $this->get($payload['url'])->assertStatus(404);
    }

    public function test_admin_fetch_and_show_match_user_payload_without_exposing_storage_path(): void
    {
        $user = $this->user();
        $ticket = $this->ticket($user);
        $message = TicketMessage::where('ticket_id', $ticket->id)->firstOrFail();
        $this->seedAttachment($ticket, $message);

        Sanctum::actingAs($user);
        $userPayload = $this->getJson('/api/v1/user/ticket/fetch?id=' . $ticket->id)
            ->assertOk()
            ->json('data.message.0.attachments');

        $adminController = app(AdminTicketController::class);
        $adminFetch = json_decode(
            $adminController->fetch(Request::create('/', 'GET', ['id' => $ticket->id]))->getContent(),
            true
        );
        $adminShow = json_decode(
            $adminController->show($ticket->id)->getContent(),
            true
        );

        $this->assertArrayHasKey('attachments', $adminFetch['data']['messages'][0]);
        $this->assertArrayHasKey('attachments', $adminShow['data']['messages'][0]);
        $this->assertStringNotContainsString('storage_path', json_encode($userPayload));
        $this->assertStringNotContainsString('storage_path', json_encode($adminFetch));
        $this->assertStringNotContainsString('storage_path', json_encode($adminShow));

        $expectedKeys = ['id', 'name', 'mime_type', 'size', 'expired', 'url'];
        $this->assertSame($expectedKeys, array_keys($adminFetch['data']['messages'][0]['attachments'][0]));
        $this->assertSame($expectedKeys, array_keys($adminShow['data']['messages'][0]['attachments'][0]));
        $this->assertSame($userPayload[0]['id'], $adminFetch['data']['messages'][0]['attachments'][0]['id']);
        $this->assertSame($userPayload[0]['name'], $adminShow['data']['messages'][0]['attachments'][0]['name']);
        $this->assertSame($userPayload[0]['mime_type'], $adminShow['data']['messages'][0]['attachments'][0]['mime_type']);
        $this->assertSame($userPayload[0]['size'], $adminShow['data']['messages'][0]['attachments'][0]['size']);
        $this->assertSame($userPayload[0]['expired'], $adminShow['data']['messages'][0]['attachments'][0]['expired']);
    }

    public function test_transaction_failure_rolls_back_and_leaves_no_orphan_files(): void
    {
        $user = $this->user();
        $ticket = $this->ticket($user);

        TicketAttachment::creating(function () {
            throw new \RuntimeException('Simulated DB insert failure');
        });

        try {
            $result = app(TicketService::class)->reply($ticket, 'Should roll back', $user->id, [
                $this->pngFile('orphan-check.png'),
            ]);
            $this->assertFalse($result);
        } finally {
            TicketAttachment::flushEventListeners();
        }

        $this->assertSame(0, TicketAttachment::count());
        $this->assertSame(1, TicketMessage::where('ticket_id', $ticket->id)->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_prune_command_deletes_only_expired_closed_ticket_attachments(): void
    {
        $userOld = $this->user('old@example.test');
        $userRecent = $this->user('recent@example.test');
        $userOpen = $this->user('open@example.test');

        $oldClosed = $this->ticket($userOld, Ticket::STATUS_CLOSED);
        $oldAttachment = $this->seedAttachment($oldClosed, TicketMessage::where('ticket_id', $oldClosed->id)->firstOrFail());
        DB::table('v2_ticket')->where('id', $oldClosed->id)->update(['updated_at' => time() - (91 * 86400)]);

        $recentClosed = $this->ticket($userRecent, Ticket::STATUS_CLOSED);
        $recentAttachment = $this->seedAttachment($recentClosed, TicketMessage::where('ticket_id', $recentClosed->id)->firstOrFail());
        DB::table('v2_ticket')->where('id', $recentClosed->id)->update(['updated_at' => time() - (30 * 86400)]);

        $oldOpen = $this->ticket($userOpen, Ticket::STATUS_OPENING);
        $openAttachment = $this->seedAttachment($oldOpen, TicketMessage::where('ticket_id', $oldOpen->id)->firstOrFail());
        DB::table('v2_ticket')->where('id', $oldOpen->id)->update(['updated_at' => time() - (120 * 86400)]);

        $validOldUrl = $oldAttachment->toAttachmentPayload()['url'];

        $exitCode = Artisan::call('ticket:prune-attachments', ['--days' => 90]);
        $this->assertSame(0, $exitCode);

        $oldAttachment->refresh();
        $recentAttachment->refresh();
        $openAttachment->refresh();

        $this->assertNotNull($oldAttachment->pruned_at);
        $this->assertFalse(Storage::disk('local')->exists($oldAttachment->storage_path));
        $this->assertTrue($oldAttachment->toAttachmentPayload()['expired']);
        $this->assertNull($oldAttachment->toAttachmentPayload()['url']);
        $this->get($validOldUrl)->assertStatus(404);

        $this->assertNull($recentAttachment->pruned_at);
        $this->assertTrue(Storage::disk('local')->exists($recentAttachment->storage_path));
        $this->assertFalse($recentAttachment->toAttachmentPayload()['expired']);

        $this->assertNull($openAttachment->pruned_at);
        $this->assertTrue(Storage::disk('local')->exists($openAttachment->storage_path));
        $this->assertFalse($openAttachment->toAttachmentPayload()['expired']);
    }

    public function test_user_ticket_upload_routes_are_rate_limited(): void
    {
        $user = $this->user();
        $ticket = $this->ticket($user);
        Sanctum::actingAs($user);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/user/ticket/reply', [
                'id' => $ticket->id,
                'message' => 'Message #' . ($i + 1),
            ])->assertOk();
        }

        $this->postJson('/api/v1/user/ticket/reply', [
            'id' => $ticket->id,
            'message' => 'Message #6 should be throttled',
        ])->assertStatus(429);

        $saveRoute = collect(app('router')->getRoutes()->getRoutes())->first(
            fn ($route) => $route->uri() === 'api/v1/user/ticket/save'
        );
        $this->assertNotNull($saveRoute);
        $this->assertContains('throttle:5,1', $saveRoute->gatherMiddleware());
    }

    public function test_upload_limit_configuration_files_are_applied(): void
    {
        $phpIni = file_get_contents(base_path('.docker/php/zz-xboard.ini'));
        $this->assertIsString($phpIni);
        $this->assertStringContainsString('upload_max_filesize = 12M', $phpIni);
        $this->assertStringContainsString('post_max_size = 16M', $phpIni);

        $octaneConfig = require base_path('config/octane.php');
        $this->assertSame(16 * 1024 * 1024, $octaneConfig['swoole']['options']['package_max_length'] ?? null);
    }
}
