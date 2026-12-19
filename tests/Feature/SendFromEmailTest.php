<?php

namespace Tests\Feature;

use App\Mail\ForwardEmail;
use App\Mail\ReplyToEmail;
use App\Mail\SendFromEmail;
use App\Models\Alias;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class SendFromEmailTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->createUser('johndoe', 'will@anonaddy.com');
    }

    #[Test]
    public function it_can_send_email_from_alias_from_file()
    {
        Mail::fake();

        Mail::assertNothingSent();

        Alias::factory()->create([
            'user_id' => $this->user->id,
            'email' => 'ebay@johndoe.'.config('anonaddy.domain'),
            'local_part' => 'ebay',
            'domain' => 'johndoe.'.config('anonaddy.domain'),
        ]);

        $extension = 'contact=ebay.com';

        $this->artisan(
            'anonaddy:receive-email',
            [
                'file' => base_path('tests/emails/email_send_from_alias.eml'),
                '--sender' => $this->user->email,
                '--recipient' => ['ebay+'.$extension.'@johndoe.anonaddy.com'],
                '--local_part' => ['ebay'],
                '--extension' => [$extension],
                '--domain' => ['johndoe.anonaddy.com'],
                '--size' => '1000',
            ]
        )->assertExitCode(0);

        $this->assertEquals(1, $this->user->aliases()->count());

        Mail::assertQueued(SendFromEmail::class, function ($mail) {
            return $mail->hasTo('contact@ebay.com');
        });
    }

    #[Test]
    public function it_can_send_from_alias_to_multiple_emails_from_file()
    {
        Mail::fake();

        Mail::assertNothingSent();

        Alias::factory()->create([
            'user_id' => $this->user->id,
            'email' => 'ebay@johndoe.'.config('anonaddy.domain'),
            'local_part' => 'ebay',
            'domain' => 'johndoe.'.config('anonaddy.domain'),
        ]);

        $extension1 = 'contact=ebay.com';
        $extension2 = 'support=ebay.com';

        $this->artisan(
            'anonaddy:receive-email',
            [
                'file' => base_path('tests/emails/email_multiple_send_from.eml'),
                '--sender' => $this->user->email,
                '--recipient' => [
                    'ebay+'.$extension1.'@johndoe.anonaddy.com',
                    'ebay+'.$extension2.'@johndoe.anonaddy.com',
                ],
                '--local_part' => ['ebay', 'ebay'],
                '--extension' => [$extension1, $extension2],
                '--domain' => ['johndoe.anonaddy.com', 'johndoe.anonaddy.com'],
                '--size' => '1000',
            ]
        )->assertExitCode(0);

        $this->assertEquals(1, $this->user->aliases()->count());

        Mail::assertQueued(SendFromEmail::class, function ($mail) {
            return $mail->hasTo('contact@ebay.com');
        });

        Mail::assertQueued(SendFromEmail::class, function ($mail) {
            return $mail->hasTo('support@ebay.com');
        });
    }

    #[Test]
    public function it_can_send_email_from_catch_all_alias_that_does_not_yet_exist()
    {
        Mail::fake();

        Mail::assertNothingSent();

        $extension = 'contact=ebay.com';

        $this->assertDatabaseMissing('aliases', [
            'email' => 'ebay@johndoe.anonaddy.com',
        ]);

        $this->artisan(
            'anonaddy:receive-email',
            [
                'file' => base_path('tests/emails/email_send_from_alias.eml'),
                '--sender' => $this->user->email,
                '--recipient' => ['ebay+'.$extension.'@johndoe.anonaddy.com'],
                '--local_part' => ['ebay'],
                '--extension' => [$extension],
                '--domain' => ['johndoe.anonaddy.com'],
                '--size' => '1000',
            ]
        )->assertExitCode(0);

        $this->assertDatabaseHas('aliases', [
            'email' => 'ebay@johndoe.anonaddy.com',
            'local_part' => 'ebay',
            'domain' => 'johndoe.anonaddy.com',
            'emails_forwarded' => 0,
            'emails_blocked' => 0,
            'emails_replied' => 0,
        ]);
        $this->assertEquals(1, $this->user->aliases()->count());

        $this->assertEquals('Created automatically by catch-all', $this->user->aliases()->first()->description);

        Mail::assertQueued(SendFromEmail::class, function ($mail) {
            return $mail->hasTo('contact@ebay.com');
        });
    }

    #[Test]
    #[TestWith(['', SendFromEmail::class])]
    #[TestWith(["In-Reply-To: <original@example.com>\r\n", ReplyToEmail::class])]
    public function it_can_send_and_reply_when_an_attached_email_has_multiple_authors(string $replyHeader, string $mailable): void
    {
        Mail::fake();

        $path = tempnam(sys_get_temp_dir(), 'send-from-');
        $content = "From: will@anonaddy.com\r\n"
            ."To: ebay+contact=ebay.com@johndoe.anonaddy.com\r\n"
            .$replyHeader
            ."Subject: Attached email\r\n"
            ."X-AnonAddy-Dmarc-Allow: Yes\r\n"
            ."MIME-Version: 1.0\r\n"
            ."Content-Type: multipart/mixed; boundary=example\r\n\r\n"
            ."--example\r\n"
            ."Content-Type: text/plain\r\n\r\n"
            ."See attached.\r\n"
            ."--example\r\n"
            ."Content-Type: message/rfc822\r\n"
            ."Content-Disposition: attachment; filename=message.eml\r\n\r\n"
            ."From: alice@example.com, bob@example.com\r\n"
            ."Sender: alice@example.com\r\n"
            ."Subject: Original email\r\n\r\n"
            ."Hello.\r\n"
            ."--example--\r\n";

        try {
            file_put_contents($path, $content);
            $this->receiveSendFromAliasEmailAtPath($path, $this->user->email);
        } finally {
            @unlink($path);
        }

        Mail::assertQueued($mailable, fn (SendFromEmail|ReplyToEmail $mail): bool => $mail->hasTo('contact@ebay.com'));
        Mail::assertNotQueued(ForwardEmail::class);
    }

    #[Test]
    public function it_does_not_send_from_alias_when_a_malformed_from_header_decodes_to_a_verified_address(): void
    {
        Mail::fake();

        $path = $this->writeSendFromEmail('"=?UTF-8?B?PHdpbGxAYW5vbmFkZHkuY29tPg==?=" <attacker@evil.com>>');

        try {
            $this->receiveSendFromAliasEmailAtPath($path, 'attacker@evil.com');
        } finally {
            @unlink($path);
        }

        Mail::assertNotQueued(SendFromEmail::class);
    }

    #[Test]
    #[TestWith(['will@anonaddy.com, attacker@evil.com'])]
    #[TestWith(['will@anonaddy.com, attacker@evil.com>'])]
    public function it_does_not_send_from_alias_when_the_from_header_lists_multiple_addresses(string $from): void
    {
        Mail::fake();

        $path = $this->writeSendFromEmail($from);

        try {
            $this->receiveSendFromAliasEmailAtPath($path, 'will@anonaddy.com');
        } finally {
            @unlink($path);
        }

        Mail::assertNotQueued(SendFromEmail::class);
    }

    protected function receiveSendFromAliasEmailAtPath(string $path, string $sender): void
    {
        Alias::factory()->create([
            'user_id' => $this->user->id,
            'email' => 'ebay@johndoe.'.config('anonaddy.domain'),
            'local_part' => 'ebay',
            'domain' => 'johndoe.'.config('anonaddy.domain'),
        ]);

        $extension = 'contact=ebay.com';

        $this->artisan(
            'anonaddy:receive-email',
            [
                'file' => $path,
                '--sender' => $sender,
                '--recipient' => ['ebay+'.$extension.'@johndoe.anonaddy.com'],
                '--local_part' => ['ebay'],
                '--extension' => [$extension],
                '--domain' => ['johndoe.anonaddy.com'],
                '--size' => '1000',
            ]
        )->assertExitCode(0);
    }

    protected function writeSendFromEmail(string $from): string
    {
        $content = "Date: Wed, 20 Feb 2019 15:00:00 +0100 (CET)\r\n"
            ."From: {$from}\r\n"
            ."To: ebay+contact=ebay.com@johndoe.anonaddy.com\r\n"
            ."Subject: Test Email\r\n"
            ."X-AnonAddy-Dmarc-Allow: Yes\r\n"
            ."Content-Type: text/plain; charset=UTF-8\r\n"
            ."\r\n"
            ."This is a test email.\r\n";

        $path = tempnam(sys_get_temp_dir(), 'send-from-');
        file_put_contents($path, $content);

        return $path;
    }
}
