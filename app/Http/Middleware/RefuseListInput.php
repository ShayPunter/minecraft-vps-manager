<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Card 6362: Fortify hands the account forms' fields on as they came, and a
 * list where text belongs (email[]=x) was a TypeError further down: a 500 and
 * a stack trace in the log for every request. Answer with the form's own error.
 */
class RefuseListInput
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('login.store', 'password.email', 'password.update')) {
            foreach (['email', 'password', 'token'] as $field) {
                if (is_array($request->input($field))) {
                    throw ValidationException::withMessages([
                        $field => __('validation.string', ['attribute' => $field]),
                    ]);
                }
            }
        }

        return $next($request);
    }
}
