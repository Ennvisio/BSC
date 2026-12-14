<?php

namespace App\Http\Middleware;

use Closure;

class MemberMiddleWare
{
    /**
     * Only those who raise requisitions (App\Support\RequisitionRaiser):
     * `member` for item requisitions, `member:service_requisitions` for
     * service ones.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return mixed
     */
    public function handle($request, Closure $next, string $kind = \App\Support\RequisitionRaiser::ITEM)
    {
        if (auth()->check()) {
            if(app(\App\Support\RequisitionRaiser::class)->sideOfUser(auth()->user(), $kind) !== null){
             return $next($request);
         }else{
              return redirect('/home');
         }
        }
       
       return redirect('/');
   }
}
