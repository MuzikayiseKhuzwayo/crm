<?php

namespace VentureDrake\LaravelCrm\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Mail\WelcomeImportedUser;
use VentureDrake\LaravelCrm\Models\Team;
use VentureDrake\LaravelCrm\Models\TeamSubscription;

class WhopProvisioningService
{
    /**
     * @return array{tier: string, is_test: bool, max_seats: int|null, max_mailboxes: int|null, max_linkedin_seats: int|null}
     */
    public function resolvePlan(?string $planId): array
    {
        $plans = config('laravel-crm.whop.plans', []);

        if ($planId && isset($plans[$planId]) && is_array($plans[$planId])) {
            return [
                'tier' => (string) ($plans[$planId]['tier'] ?? 'ignition'),
                'is_test' => (bool) ($plans[$planId]['is_test'] ?? false),
                'max_seats' => $plans[$planId]['max_seats'] ?? 2,
                'max_mailboxes' => $plans[$planId]['max_mailboxes'] ?? 5,
                'max_linkedin_seats' => $plans[$planId]['max_linkedin_seats'] ?? 1,
            ];
        }

        return [
            'tier' => 'ignition',
            'is_test' => false,
            'max_seats' => 2,
            'max_mailboxes' => 5,
            'max_linkedin_seats' => 1,
        ];
    }

    /**
     * Provision, upgrade, or deactivate an isolated tenant workspace from a Whop webhook event.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function handleEvent(array $payload): array
    {
        $action = strtolower((string) ($payload['action'] ?? 'membership.went_valid'));
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;

        $email = $this->extractEmail($data, $payload);
        $membershipId = $this->extractString($data, ['id', 'membership_id']) ?? $this->extractString($payload, ['membership_id']);
        $whopUserId = $this->extractString($data, ['user_id', 'user.id']);
        $planId = $this->extractString($data, ['plan_id', 'plan.id']) ?? $this->extractString($payload, ['plan_id']);
        $name = $this->extractString($data, ['user.name', 'user.username', 'name']) ?? $this->deriveNameFromEmail($email);

        $deactivationEvents = [
            'membership.went_invalid',
            'membership.deactivated',
            'membership.cancelled',
            'membership.canceled',
            'payment.failed',
        ];

        if (in_array($action, $deactivationEvents, true)) {
            return $this->deactivate($membershipId, $email, $payload);
        }

        if (! $email) {
            throw new \InvalidArgumentException('A valid buyer email is required to provision a workspace.');
        }

        return $this->activate(
            email: $email,
            name: $name,
            planId: $planId,
            membershipId: $membershipId,
            whopUserId: $whopUserId,
            rawPayload: $payload,
        );
    }

    /**
     * Resend the confirmation & set-password email for an existing provisioned buyer.
     */
    public function resendConfirmation(string $email): bool
    {
        $normalized = strtolower(trim($email));
        $userModel = $this->userModelClass();

        $user = $userModel::whereRaw('LOWER(email) = ?', [$normalized])->first();
        if (! $user) {
            return false;
        }

        $subscription = TeamSubscription::withoutGlobalScopes()
            ->where(function ($query) use ($normalized, $user) {
                $query->whereRaw('LOWER(email) = ?', [$normalized])
                    ->orWhere('user_id', $user->id);
            })
            ->where('status', 'active')
            ->first();

        if (! $subscription) {
            return false;
        }

        $this->sendConfirmationEmail($user);

        return true;
    }

    /**
     * @param  array<string, mixed>  $rawPayload
     * @return array<string, mixed>
     */
    protected function activate(
        string $email,
        string $name,
        ?string $planId,
        ?string $membershipId,
        ?string $whopUserId,
        array $rawPayload,
    ): array {
        $normalizedEmail = strtolower(trim($email));
        $plan = $this->resolvePlan($planId);
        $userModel = $this->userModelClass();

        $result = DB::transaction(function () use (
            $normalizedEmail,
            $name,
            $planId,
            $plan,
            $membershipId,
            $whopUserId,
            $rawPayload,
            $userModel
        ) {
            $user = $userModel::whereRaw('LOWER(email) = ?', [$normalizedEmail])->first();
            $isNewUser = false;

            if (! $user) {
                $isNewUser = true;
                $userAttributes = [
                    'name' => $name,
                    'email' => $normalizedEmail,
                    'password' => Hash::make(Str::random(48)),
                ];

                if (Schema::hasColumn($userModel::make()->getTable(), 'crm_access')) {
                    $userAttributes['crm_access'] = 1;
                }

                $user = $userModel::create($userAttributes);
            } elseif (Schema::hasColumn($user->getTable(), 'crm_access') && ! $user->crm_access) {
                $user->forceFill(['crm_access' => 1])->save();
            }

            $existingSubscription = TeamSubscription::withoutGlobalScopes()
                ->when($membershipId, fn ($q) => $q->where('whop_membership_id', $membershipId))
                ->when(! $membershipId, fn ($q) => $q->where('user_id', $user->id))
                ->first();

            if (! $existingSubscription) {
                $existingSubscription = TeamSubscription::withoutGlobalScopes()
                    ->where('user_id', $user->id)
                    ->first();
            }

            $teamId = $existingSubscription?->team_id;

            if (! $teamId) {
                $teamTable = (new Team)->getTable();
                $teamAttributes = [
                    'name' => $name."'s Workspace",
                    'user_id' => $user->id,
                ];
                if (Schema::hasColumn($teamTable, 'external_id')) {
                    $teamAttributes['external_id'] = (string) Str::uuid();
                }
                if (Schema::hasColumn($teamTable, 'personal_team')) {
                    $teamAttributes['personal_team'] = true;
                }

                $team = Team::withoutGlobalScopes()->create($teamAttributes);
                $teamId = $team->id;

                $pivotTable = config('laravel-crm.db_table_prefix', 'crm_').'team_user';
                if (Schema::hasTable($pivotTable)) {
                    DB::table($pivotTable)->updateOrInsert(
                        ['crm_team_id' => $teamId, 'user_id' => $user->id],
                        ['created_at' => now(), 'updated_at' => now()]
                    );
                }

                if (Schema::hasColumn($user->getTable(), 'current_team_id') && empty($user->current_team_id)) {
                    $user->forceFill(['current_team_id' => $teamId])->save();
                }
            }

            if ($existingSubscription) {
                $existingSubscription->forceFill([
                    'team_id' => $teamId,
                    'user_id' => $user->id,
                    'whop_membership_id' => $membershipId ?? $existingSubscription->whop_membership_id,
                    'whop_user_id' => $whopUserId ?? $existingSubscription->whop_user_id,
                    'whop_plan_id' => $planId ?? $existingSubscription->whop_plan_id,
                    'tier' => $plan['tier'],
                    'status' => 'active',
                    'is_test' => $plan['is_test'],
                    'max_seats' => $plan['max_seats'],
                    'max_mailboxes' => $plan['max_mailboxes'],
                    'max_linkedin_seats' => $plan['max_linkedin_seats'],
                    'email' => $normalizedEmail,
                    'activated_at' => $existingSubscription->activated_at ?? now(),
                    'cancelled_at' => null,
                    'raw_payload' => $rawPayload,
                ])->save();
                $subscription = $existingSubscription;
            } else {
                $subscription = TeamSubscription::withoutGlobalScopes()->create([
                    'external_id' => (string) Str::uuid(),
                    'team_id' => $teamId,
                    'user_id' => $user->id,
                    'provider' => 'whop',
                    'whop_membership_id' => $membershipId,
                    'whop_user_id' => $whopUserId,
                    'whop_plan_id' => $planId,
                    'tier' => $plan['tier'],
                    'status' => 'active',
                    'is_test' => $plan['is_test'],
                    'max_seats' => $plan['max_seats'],
                    'max_mailboxes' => $plan['max_mailboxes'],
                    'max_linkedin_seats' => $plan['max_linkedin_seats'],
                    'email' => $normalizedEmail,
                    'activated_at' => now(),
                    'raw_payload' => $rawPayload,
                ]);
            }

            return [
                'user' => $user,
                'team_id' => $teamId,
                'subscription' => $subscription,
                'is_new_user' => $isNewUser,
            ];
        });

        $emailSent = false;
        if ($result['is_new_user'] || empty($result['user']->email_verified_at)) {
            $this->sendConfirmationEmail($result['user']);
            $emailSent = true;
        }

        return [
            'status' => 'provisioned',
            'team_id' => $result['team_id'],
            'user_id' => $result['user']->id,
            'subscription_id' => $result['subscription']->id,
            'tier' => $result['subscription']->tier,
            'is_test' => $result['subscription']->is_test,
            'confirmation_email_sent' => $emailSent,
        ];
    }

    /**
     * @param  array<string, mixed>  $rawPayload
     * @return array<string, mixed>
     */
    protected function deactivate(?string $membershipId, ?string $email, array $rawPayload): array
    {
        $query = TeamSubscription::withoutGlobalScopes();

        if ($membershipId) {
            $query->where('whop_membership_id', $membershipId);
        } elseif ($email) {
            $query->whereRaw('LOWER(email) = ?', [strtolower(trim($email))]);
        } else {
            return ['status' => 'ignored', 'reason' => 'no_identifier'];
        }

        $subscription = $query->first();
        if (! $subscription) {
            return ['status' => 'not_found'];
        }

        $subscription->forceFill([
            'status' => 'inactive',
            'cancelled_at' => now(),
            'raw_payload' => $rawPayload,
        ])->save();

        return [
            'status' => 'deactivated',
            'team_id' => $subscription->team_id,
            'subscription_id' => $subscription->id,
        ];
    }

    protected function sendConfirmationEmail(object $user): void
    {
        $token = Password::createToken($user);

        $setPasswordUrl = route('laravel-crm.password.reset', [
            'token' => $token,
            'email' => $user->getEmailForPasswordReset(),
        ]);

        Mail::send(new WelcomeImportedUser(
            name: (string) $user->name,
            recipientEmail: (string) $user->email,
            setPasswordUrl: $setPasswordUrl,
        ));
    }

    protected function userModelClass(): string
    {
        return config('auth.providers.users.model', User::class);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $payload
     */
    protected function extractEmail(array $data, array $payload): ?string
    {
        $candidate = $this->extractString($data, ['email', 'user.email', 'member.email', 'customer.email'])
            ?? $this->extractString($payload, ['email', 'user.email']);

        if (! $candidate || ! filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return strtolower(trim($candidate));
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  array<int, string>  $paths
     */
    protected function extractString(array $source, array $paths): ?string
    {
        foreach ($paths as $path) {
            $value = data_get($source, $path);
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    protected function deriveNameFromEmail(?string $email): string
    {
        if (! $email) {
            return 'Alchemy Operator';
        }

        $local = strstr($email, '@', true) ?: $email;

        return Str::title(str_replace(['.', '_', '-'], ' ', $local));
    }
}
