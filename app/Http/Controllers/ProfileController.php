<?php

namespace App\Http\Controllers;

use App\Http\Requests\User\ProfileUpdateRequest;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Throwable;

class ProfileController extends Controller {
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): Response {
        return Inertia::render('Profile/Edit', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'success' => session('success'),
            'status' => session('status'),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse {
        $user = $request->user();
        $data = $request->validated();
        $profilePicture = $data['profile_picture'] ?? null;

        if ($profilePicture instanceof UploadedFile) {
            if ($user->profile_picture) {
                Storage::disk('r2')->deleteDirectory(dirname($user->profile_picture));
            }

            try {
                $data['profile_picture'] = $profilePicture->store('profile_pictures/' . Str::random(10), 'r2');

                if ($data['profile_picture'] === false) {
                    throw new RuntimeException('Profile picture upload returned false.');
                }
            } catch (Throwable $exception) {
                Log::error('Profile picture upload failed', [
                    'disk' => 'r2',
                    'user_id' => $user->id,
                    'old_profile_picture' => $user->profile_picture,
                    'original_name' => $profilePicture->getClientOriginalName(),
                    'message' => $exception->getMessage(),
                ]);

                throw $exception;
            }
        }

        $user->fill($data);

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        $user->save();

        return Redirect::route('profile.edit')->with('success', 'Profile updated.');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        if ($user->profile_picture) {
            Storage::disk('r2')->deleteDirectory(dirname($user->profile_picture));
        }

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
