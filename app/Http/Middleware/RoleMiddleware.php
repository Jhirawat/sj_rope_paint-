<?php
namespace App\Http\Middleware;
use Closure; use Illuminate\Http\Request;
class RoleMiddleware { public function handle(Request $request, Closure $next, ...$roles){ if(!auth()->check()) return redirect()->route('login'); if(!in_array(auth()->user()->role, $roles) && auth()->user()->role !== 'super_admin') abort(403,'Unauthorized'); if(auth()->user()->must_change_pin && !$request->routeIs('staff.pin.*')) return redirect()->route('staff.pin.edit'); return $next($request); }}
