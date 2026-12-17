<?php

namespace VentureDrake\LaravelCrm\Livewire\AlchemyAi;

use Illuminate\Support\Str;
use Livewire\Component;
use Mary\Traits\Toast;
use VentureDrake\LaravelCrm\Services\Ai\AiProviderInterface;
use VentureDrake\LaravelCrm\Services\Ai\AlchemyAiContextBuilder;

class ChatIndex extends Component
{
    use Toast;

    public string $prompt = '';

    public ?string $errorMessage = null;

    public ?string $activeModel = null;

    /**
     * @var array<int, array{id: string, role: string, content: string, model?: string, created_at: string}>
     */
    public array $messages = [];

    /**
     * @var array<string, mixed>
     */
    public array $contextSnapshot = [];

    public function mount(): void
    {
        $this->contextSnapshot = app(AlchemyAiContextBuilder::class)->snapshot();
        $this->messages = session($this->sessionKey(), []);
        $this->activeModel = (string) config('laravel-crm.alchemy_ai.cloudflare.model', '@cf/meta/llama-3.3-70b-instruct-fp8-fast');
    }

    public function useStarter(string $starter): void
    {
        $this->prompt = $starter;
        $this->send();
    }

    public function send(): void
    {
        $text = trim($this->prompt);
        if ($text === '') {
            return;
        }

        $this->errorMessage = null;

        $this->messages[] = [
            'id' => (string) Str::uuid(),
            'role' => 'user',
            'content' => $text,
            'created_at' => now()->format('H:i'),
        ];

        $this->prompt = '';

        $provider = app(AiProviderInterface::class);
        $contextBuilder = app(AlchemyAiContextBuilder::class);
        $this->contextSnapshot = $contextBuilder->snapshot();

        if (! $provider->isConfigured()) {
            $this->errorMessage = 'Alchemy AI is not configured yet. Set CLOUDFLARE_ACCOUNT_ID and CLOUDFLARE_AI_API_TOKEN in your environment.';
            session([$this->sessionKey() => $this->messages]);

            return;
        }

        $apiMessages = [
            [
                'role' => 'system',
                'content' => $contextBuilder->buildSystemPrompt($this->contextSnapshot),
            ],
        ];

        foreach (array_slice($this->messages, -12) as $msg) {
            if (in_array($msg['role'], ['user', 'assistant'], true)) {
                $apiMessages[] = [
                    'role' => $msg['role'],
                    'content' => $msg['content'],
                ];
            }
        }

        try {
            $reply = $provider->chat($apiMessages, [
                'max_tokens' => 900,
                'temperature' => 0.4,
            ]);

            $this->activeModel = $reply['model'];
            $this->messages[] = [
                'id' => (string) Str::uuid(),
                'role' => 'assistant',
                'content' => $reply['content'],
                'model' => $reply['model'],
                'created_at' => now()->format('H:i'),
            ];
        } catch (\Throwable $e) {
            $this->errorMessage = $e->getMessage();
        }

        session([$this->sessionKey() => array_slice($this->messages, -30)]);
    }

    public function clearThread(): void
    {
        $this->messages = [];
        $this->errorMessage = null;
        session()->forget($this->sessionKey());
        $this->success('Conversation cleared.');
    }

    protected function sessionKey(): string
    {
        $userId = auth()->id() ?? 'guest';
        $teamId = auth()->user()?->current_team_id ?? 'default';

        return "alchemy_ai_thread_{$userId}_{$teamId}";
    }

    public function render()
    {
        return view('laravel-crm::livewire.alchemy-ai.chat-index', [
            'isConfigured' => app(AiProviderInterface::class)->isConfigured(),
            'starters' => [
                'Audit my current channel health, DNS readiness, and warmup priorities.',
                'Draft a 3-touch LinkedIn + Email outreach sequence for B2B founders.',
                'Write 3 high-intent comment angles I can post on prospect threads today.',
                'Summarize my open pipeline and recommend my top 3 next actions.',
            ],
        ]);
    }
}
