<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Oai\OaiPmhService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class OaiPmhController extends Controller
{
    /**
     * Endpoint OAI-PMH 2.0 (GET dan POST form-encoded).
     */
    public function __invoke(Request $request, OaiPmhService $oai): Response
    {
        $params = $this->rawParameters($request->isMethod('POST') ? $request->getContent() : (string) $request->server('QUERY_STRING'));

        return response($oai->handle($params, route('oai')), 200, [
            'Content-Type' => 'text/xml; charset=UTF-8',
        ]);
    }

    /**
     * Membaca query string/body apa adanya. PHP hanya menyimpan nilai terakhir dari nama yang
     * berulang, padahal OAI-PMH mewajibkan badArgument untuk argumen berulang (§3.1.1).
     *
     * @return array<string, string|array<int, string>>
     */
    private function rawParameters(string $raw): array
    {
        $params = [];
        foreach (array_filter(explode('&', $raw), fn (string $pair) => $pair !== '') as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $name = urldecode($name);
            $value = urldecode($value);
            if (str_ends_with($name, '[]')) {
                $name = substr($name, 0, -2);
                $params[$name] = [...(array) ($params[$name] ?? []), $value];
            } elseif (array_key_exists($name, $params)) {
                $params[$name] = [...(array) $params[$name], $value];
            } else {
                $params[$name] = $value;
            }
        }

        return $params;
    }
}
