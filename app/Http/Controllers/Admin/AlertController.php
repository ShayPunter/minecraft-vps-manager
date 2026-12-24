<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\AlertSetting;
use App\Models\User;
use App\Servers\AlertWebhook;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin → Alerts (#6545): the webhook alerts are posted to besides mail. The address is stored
 * encrypted and never sent back to the browser, only its host.
 */
class AlertController extends Controller
{
    public function __construct(private readonly AlertWebhook $webhook) {}

    public function edit(): Response
    {
        $mail = config('minecraft.alert_mail');

        return Inertia::render('admin/alerts/Edit', [
            'webhook' => [
                'source' => $this->webhook->source(),
                'host' => $this->webhook->host(),
                'updated_at' => AlertSetting::query()->first()?->updated_at?->toIso8601String(),
            ],
            'mail' => [
                'to' => is_string($mail) && $mail !== ''
                    ? [$mail]
                    : User::query()->where('role', Role::Admin)->orderBy('email')->pluck('email')->all(),
                // A mailer that only writes to the log.
                'delivers' => ! in_array(config('mail.default'), ['log', 'array'], true),
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate(
            ['webhook_url' => ['required', 'string', 'max:2048', 'url:https']],
            ['webhook_url.required' => 'Paste the webhook\'s address.', 'webhook_url.url' => 'Use the full https:// address.'],
        );
        $problem = $this->webhook->problemWith($data['webhook_url']);

        if ($problem !== null) {
            throw ValidationException::withMessages(['webhook_url' => $problem]);
        }

        // A new row, not a changed one: Eloquent decrypts the old value to compare, and that
        // fails when APP_KEY has changed since.
        DB::transaction(function () use ($data, $request): void {
            AlertSetting::query()->delete();
            $row = new AlertSetting;
            $row->webhook_url = $data['webhook_url'];
            $row->updated_by = $request->user()?->id;
            $row->save();
        });

        Log::info('Alert webhook saved', ['by' => $request->user()?->id, 'host' => $this->webhook->host()]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Saved. Send a test alert to check that it arrives.']);

        return to_route('admin.alerts.edit');
    }

    public function destroy(Request $request): RedirectResponse
    {
        AlertSetting::query()->delete();

        Log::info('Alert webhook removed', ['by' => $request->user()?->id]);
        Inertia::flash('toast', ['type' => 'success', 'message' => $this->webhook->source() === AlertWebhook::FROM_ENV
            ? 'Removed. Alerts go to the webhook in the environment settings again.'
            : 'Removed. Alerts only go out by mail now.']);

        return to_route('admin.alerts.edit');
    }

    public function test(Request $request): RedirectResponse
    {
        if ($this->webhook->source() === null) {
            throw ValidationException::withMessages(['test' => 'Save a webhook first.']);
        }

        $error = $this->webhook->send('Test alert', "Sent by {$request->user()?->name} from Admin → Alerts. Nothing is wrong.");

        if ($error !== null) {
            throw ValidationException::withMessages(['test' => "The test alert didn't arrive. {$error}"]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => "The test alert arrived at {$this->webhook->host()}."]);

        return to_route('admin.alerts.edit');
    }
}
