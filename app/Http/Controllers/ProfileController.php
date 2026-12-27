<?php

namespace App\Http\Controllers;

use App\Enums\ActivityEvent;
use App\Services\Audit\ActivityLogger;
use App\Services\Notifications\NotificationCopies;
use App\Services\Users\StaffDetailsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class ProfileController extends Controller
{
    public function __construct(private ActivityLogger $activity, private StaffDetailsService $details) {}

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user)],
            'avatar_url' => ['nullable', 'url', 'max:2048'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40', 'regex:/^[0-9+()\-. ]+$/'],
            ...Arr::only(StaffDetailsService::rules(), StaffDetailsService::OWN),
            // The address receives password resets, so changing it needs proof that this is still the owner.
            'current_password' => [Rule::requiredIf(fn () => mb_strtolower(trim((string) $request->input('email'))) !== mb_strtolower($user->email)), 'nullable', 'current_password'],
        ], ['phone.regex' => 'Use only digits, spaces, + ( ) - and dots.']);
        $workspace = $request->attributes->get('workspace');

        $user->update(Arr::except($data, ['current_password', ...StaffDetailsService::OWN]));
        $details = $workspace && ! $user->isSuperAdmin() ? $this->details->save($workspace, $user, Arr::only($data, StaffDetailsService::OWN)) : [];

        if ($user->wasChanged() || $details) {
            $this->activity->log(ActivityEvent::UserProfileUpdated, $workspace, $user, $user, [
                'name' => $user->name,
                'fields' => [...array_values(array_diff(array_keys($user->getChanges()), ['updated_at'])), ...$details],
            ]);
        }

        return back()->with('status', 'Profile updated.');
    }

    /** Whether Slack copies are possible. Asked by the profile page itself, so that showing a page needs no lookup. */
    public function notificationChoices(): JsonResponse
    {
        return response()->json(['data' => ['slack_available' => NotificationCopies::slackAvailable()]]);
    }

    /** Copies of portal notifications. The portal itself always shows them. */
    public function notifications(Request $request): RedirectResponse
    {
        $user = $request->user();
        $user->forceFill(['notification_copies' => ['email' => $request->boolean('email'), 'slack' => NotificationCopies::slackAvailable() && $request->boolean('slack')]])->save();

        return back()->with('status', 'Notification copies saved.');
    }

    public function password(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user = $request->user();
        $user->update(['password' => $data['password']]);

        // Invalidates every other session and refreshes this device's remember-me cookie.
        Auth::logoutOtherDevices($data['password']);
        $user->tokens()->delete();

        $this->activity->log(ActivityEvent::UserPasswordChanged, $request->attributes->get('workspace'), $user, $user, ['name' => $user->name]);

        return back()->with('status', 'Password changed. Other sessions have been signed out.');
    }
}
