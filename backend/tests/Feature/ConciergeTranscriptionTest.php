<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ConciergeTranscriptionTest extends TestCase
{
    use RefreshDatabase;

    private const ROUTE = '/api/v1/me/movie-concierge/transcribe';

    private const GROQ = 'https://api.groq.com/openai/v1/audio/transcriptions';

    protected function setUp(): void
    {
        parent::setUp();
        config(['concierge.endpoint' => 'https://api.groq.com/openai/v1/chat/completions', 'concierge.key' => 'groq-fixture',
            'concierge-transcription.enabled' => true, 'concierge-transcription.model' => 'whisper-large-v3-turbo']);
        if (config('cache.limiter') === 'redis-coordination') {
            Cache::store('redis-coordination')->getStore()->setPrefix('transcription-test-'.bin2hex(random_bytes(8)));
        }
        Http::preventStrayRequests();
    }

    private function recording(): UploadedFile
    {
        $samples = str_repeat("\0", 16000);
        $pcm = "\x01\x00\x01\x00".pack('V2v2', 16000, 32000, 2, 16);

        return UploadedFile::fake()->createWithContent('movie-voice.wav',
            'RIFF'.pack('V', 36 + strlen($samples)).'WAVEfmt '.pack('V', 16).$pcm.'data'.pack('V', strlen($samples)).$samples);
    }

    private function transcribe(array $input = [])
    {
        return $this->post(self::ROUTE, $input + ['audio' => $this->recording()], ['Accept' => 'application/json']);
    }

    public function test_private_route_rejects_guests_unverified_and_ineligible_accounts(): void
    {
        Http::fake();
        $this->transcribe()->assertUnauthorized();
        $this->actingAs(User::factory()->unverified()->create(), 'web')->transcribe()->assertForbidden();
        Auth::forgetGuards();
        $banned = User::factory()->create();
        $banned->forceFill(['account_status' => 'banned'])->save();
        $this->actingAs($banned, 'web')->transcribe()->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_rejects_missing_spoofed_and_oversize_audio_before_forwarding(): void
    {
        Http::fake();
        $this->actingAs(User::factory()->create(), 'web');
        $this->post(self::ROUTE, [], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('audio');
        $this->transcribe(['audio' => UploadedFile::fake()->createWithContent('note.webm', str_repeat('not-a-recording', 100))])
            ->assertUnprocessable()->assertJsonValidationErrors('audio');
        $this->transcribe(['audio' => UploadedFile::fake()->create('long.wav', 1025, 'audio/wav')])
            ->assertUnprocessable()->assertJsonValidationErrors('audio');
        Http::assertNothingSent();
    }

    public function test_multipart_uses_fixed_host_and_preserves_recognized_language(): void
    {
        Http::fake([self::GROQ => Http::response(['text' => 'Un film pour ce soir.', 'language' => 'french', 'duration' => 2.5])]);
        $user = User::factory()->create();
        $this->actingAs($user, 'web')->transcribe(['language' => 'en', 'model' => 'ignored', 'url' => 'https://example.test/audio'])
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson(['data' => ['text' => 'Un film pour ce soir.']]);
        Http::assertSent(function ($request) {
            $parts = array_column($request->data(), 'contents', 'name');

            return $request->url() === self::GROQ
                && $request->hasHeader('Authorization', 'Bearer groq-fixture')
                && ($parts['model'] ?? null) === 'whisper-large-v3-turbo' && ($parts['response_format'] ?? null) === 'verbose_json'
                && $request->hasFile('file', filename: 'recording.wav') && ! isset($parts['language']) && ! isset($parts['url']);
        });
        Http::assertSentCount(1);
    }

    public function test_unconfigured_provider_and_upstream_failures_are_distinct_and_sanitized(): void
    {
        Http::fake([self::GROQ => Http::sequence()
            ->pushStatus(429, ['Retry-After' => '18'])
            ->pushFailedConnection()
            ->push(['text' => 'Too long.', 'duration' => 60])]);
        $this->actingAs(User::factory()->create(), 'web');
        config(['concierge.endpoint' => 'https://api.openai.com/v1/chat/completions']);
        $this->transcribe()->assertServiceUnavailable()->assertJsonPath('code', 'TRANSCRIPTION_UNCONFIGURED');
        Http::assertNothingSent();
        config(['concierge.endpoint' => 'https://api.groq.com/openai/v1/chat/completions']);
        $this->transcribe()->assertTooManyRequests()->assertHeader('Retry-After', '18')->assertJsonPath('code', 'TRANSCRIPTION_RATE_LIMITED');
        $this->transcribe()->assertServiceUnavailable()->assertJsonPath('code', 'TRANSCRIPTION_UNAVAILABLE');
        $this->transcribe()->assertUnprocessable()->assertJsonPath('code', 'TRANSCRIPTION_INVALID_AUDIO');
    }

    public function test_voice_limits_are_per_session_owner_and_independent_of_text(): void
    {
        Http::fake([self::GROQ => Http::response(['text' => 'Movie night.', 'duration' => 2])]);
        $first = User::factory()->create();
        $second = User::factory()->create();
        $this->actingAs($first, 'web');
        for ($i = 0; $i < 4; $i++) {
            $this->transcribe(['user_id' => $second->id])->assertOk();
        }
        $this->transcribe()->assertTooManyRequests()->assertHeader('Cache-Control', 'no-store, private');
        Auth::forgetGuards();
        $this->actingAs($second, 'web')->transcribe()->assertOk();
        config(['concierge.key' => null]);
        $this->postJson('/api/v1/me/movie-concierge', ['prompt' => 'Calculate taxes'])->assertOk()->assertJsonPath('meta.interpreter', 'basic');
        Http::assertSentCount(5);
    }

    public function test_transport_can_close_the_multipart_stream_on_network_failure(): void
    {
        Http::fake(function ($request) {
            $file = array_column($request->data(), 'contents', 'name')['file'];
            $file->close();

            throw new ConnectionException('Synthetic network failure');
        });
        $this->actingAs(User::factory()->create(), 'web')->transcribe()
            ->assertServiceUnavailable()->assertJsonPath('code', 'TRANSCRIPTION_UNAVAILABLE');
    }
}
