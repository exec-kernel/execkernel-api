<?php
declare(strict_types=1);
namespace ExecKernelApi\Http\Observability;

use Psr\Http\Message\ServerRequestInterface;

final class RequestTrace
{
    public static function valid(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D',$value)===1;
    }
    public static function resolve(ServerRequestInterface $request, ?callable $factory=null): string
    {
        $headers=$request->getHeader('X-Trace-Id');
        if(count($headers)===1 && self::valid($headers[0])) return $headers[0];
        $attribute=$request->getAttribute('trace_id');
        if(self::valid($attribute)) return $attribute;
        if($factory!==null){
            $candidate=$factory();
            if(self::valid($candidate))return $candidate;
        }
        return bin2hex(random_bytes(16));
    }
}
