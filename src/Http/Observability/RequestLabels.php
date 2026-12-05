<?php
declare(strict_types=1);
namespace ExecKernelApi\Http\Observability;

use Psr\Http\Message\ServerRequestInterface;

/** Bounded labels for this application's fixed route surface, not raw request data. */
final class RequestLabels
{
    public static function endpoint(ServerRequestInterface $request): string
    {
        $path=$request->getUri()->getPath();
        if(in_array($path,[
            '/healthz','/internal/metrics','/execkernel/session/start',
            '/execkernel/session/next','/execkernel/session/resume','/execkernel/graph/inspect'
        ],true))return $path;
        if(preg_match('~^/execkernel/sessions/[^/]+/status$~D',$path)===1)return '/execkernel/sessions/{session_id}/status';
        if(preg_match('~^/execkernel/session/[^/]+$~D',$path)===1)return '/execkernel/session/{session_id}';
        return '<unmatched>';
    }
    public static function method(ServerRequestInterface $request): string
    {
        $method=$request->getMethod();
        return in_array($method,['GET','POST','DELETE','HEAD','PUT','PATCH','OPTIONS','CONNECT','TRACE'],true)?$method:'OTHER';
    }
}
