<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Audit;
use App\Services\OwnerSecurity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\Response;

class OwnerAuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|email|max:254',
            'password' => 'required|string|max:72',
            'code' => 'nullable|string|max:32',
        ]);
        if (strlen($data['password']) > 72) {
            abort(401, 'Credenciales incorrectas.');
        }

        [$user,$sid,$mfaVerified] = DB::transaction(function () use ($data,$request) {
            $owner = User::where('email', strtolower($data['email']))
                ->where('is_owner', true)->lockForUpdate()->first();
            if (!$owner || !Hash::check($data['password'], $owner->password)) {
                abort(401, 'Credenciales incorrectas.');
            }
            $mfa=OwnerSecurity::mfa($owner->id);
            abort_if(!$mfa && app()->environment('production'),403,'Configura 2FA desde la terminal del servidor.');
            if($mfa && !OwnerSecurity::verify($owner->id,(string)($data['code']??''))) {
                throw \Illuminate\Validation\ValidationException::withMessages(['code'=>'Código 2FA o de recuperación requerido o inválido.']);
            }
            $previous=$request->session()->get('runia.owner_session');
            if(is_string($previous)&&\Illuminate\Support\Str::isUuid($previous)) OwnerSecurity::query($owner->id)->where('id',$previous)->update(['revoked_at'=>now()]);
            Audit::record('owner.login', null, [], $owner->id);
            return [$owner,OwnerSecurity::register($owner->id,$request),$mfa!==null];
        });

        Auth::guard('web')->login($user, false);
        $request->session()->regenerate();
        $request->session()->put([
            'runia.authenticated_at' => time(),
            'runia.owner_session' => $sid,
            'runia.mfa_verified' => $mfaVerified,
            'runia.last_activity_at' => time(),
            'runia.password_fingerprint' => hash('sha256', $user->password),
        ]);

        return response()->json([
            'user' => $user->only('id', 'name', 'email'),
            'session' => [
                'idle_timeout_minutes' => (int) config('session.lifetime'),
                'absolute_timeout_seconds' => config('runia.owner_session_seconds'),
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => $request->user('web')->only('id', 'name', 'email')]);
    }

    public function logout(Request $request): Response
    {
        OwnerSecurity::query($request->user('web')->id)->where('id',$request->session()->get('runia.owner_session'))->update(['revoked_at'=>now()]);
        Audit::record('owner.logout', null, [], $request->user('web')->id);
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent()->header('Cache-Control', 'no-store');
    }
}
