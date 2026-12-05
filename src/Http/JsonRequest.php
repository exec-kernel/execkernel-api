<?php
declare(strict_types=1);

namespace ExecKernelApi\Http;

/** Validate the JSON wire shape before PHP can discard duplicate keys or overflow integers. */
final class JsonRequest
{
    public static function decode(string $body): array
    {
        $object=json_decode($body,false,512,JSON_THROW_ON_ERROR);
        if (!$object instanceof \stdClass) {
            throw new \JsonException('Expected JSON object');
        }
        $stack=[];
        $length=strlen($body);
        for ($i=0;$i<$length;++$i) {
            $c=$body[$i];
            if ($c==='{' || $c==='[') {
                $stack[]=$c==='{'?[]:null;
                continue;
            }
            if ($c==='}' || $c===']') {
                array_pop($stack);
                continue;
            }
            if ($c==='"') {
                $start=$i;
                for (++$i;$i<$length;++$i) {
                    if ($body[$i]==="\\") { ++$i; continue; }
                    if ($body[$i]==='"') break;
                }
                $depth=count($stack);
                if ($depth===0 || $stack[$depth-1]===null) continue;
                $after=$i+1;
                while ($after<$length && str_contains(" \t\r\n",$body[$after])) ++$after;
                if ($after===$length || $body[$after]!==':') continue;
                $key=json_decode(substr($body,$start,$i-$start+1),true,512,JSON_THROW_ON_ERROR);
                if (isset($stack[$depth-1][$key])) throw new \JsonException('Duplicate JSON field');
                $stack[$depth-1][$key]=true;
                continue;
            }
            if ($c==='-' || ($c>='0' && $c<='9')) {
                // Syntax is already checked. Preserve integer identity rather than
                // silently decoding an out-of-range integer as an approximate float.
                if (preg_match('/\G-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?/',$body,$match,0,$i)!==1) {
                    throw new \JsonException('Invalid numeric token');
                }
                $token=$match[0];
                $number=json_decode($token,true,512,JSON_THROW_ON_ERROR);
                $significand = preg_split('/[eE]/', $token, 2)[0];
                if ((!strpbrk($token,'.eE') && !is_int($number)) ||
                    (is_float($number) && (!is_finite($number)
                        || ($number == 0.0 && preg_match('/[1-9]/', $significand))))) {
                    throw new \JsonException('Number outside supported range');
                }
                $i+=strlen($token)-1;
            }
        }
        return get_object_vars($object);
    }
}
