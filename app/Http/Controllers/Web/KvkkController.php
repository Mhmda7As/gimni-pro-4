<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\KvkkPolicyService;
use Illuminate\Contracts\View\View;

class KvkkController extends Controller
{
    public function current(KvkkPolicyService $kvkk): View
    {
        return $this->show($kvkk->currentVersion(), $kvkk);
    }

    public function show(string $version, KvkkPolicyService $kvkk): View
    {
        $policy = $kvkk->getVersion($version);

        if ($policy === null) {
            abort(404);
        }

        return view('kvkk.show', [
            'policy' => $policy,
        ]);
    }
}
