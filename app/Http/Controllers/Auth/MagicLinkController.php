<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Auth\MagicLinkService;
use App\Services\Auth\SignInService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class MagicLinkController extends Controller
{
    public function __construct(private MagicLinkService $links) {}

    public function create(): View
    {
        return view('welcome', ['page' => 'magic-link']);
    }

    /** The answer is the same whether or not the address has an account. */
    public function store(Request $request): RedirectResponse
    {
        $this->links->request($request->validate(['email' => ['required', 'email', 'max:255']])['email'], $request->ip());

        return back()->with('status', 'If that address belongs to a client account, a sign-in link is on its way. It works once and expires in 15 minutes.');
    }

    /** Opening the link only shows a button: mail scanners that follow links must not use it up. */
    public function show(string $token): View
    {
        return view('welcome', ['page' => 'magic-link-confirm', 'pageData' => ['token' => $token]]);
    }

    public function consume(Request $request, SignInService $signIn): RedirectResponse
    {
        $user = $this->links->consume($request->validate(['token' => ['required', 'string', 'max:100']])['token']);

        return $user ? $signIn->start($request, $user) : redirect()->route('magic-link.create')->withErrors(['email' => 'That link has expired or was already used. Ask for a new one.']);
    }
}
