<?php
namespace Proofhound;

// Thin cURL wrapper. multi() runs requests concurrently so an agent step
// that needs six endpoints waits for the slowest one, not the sum.
class Http
{
    public static function request(string $method, string $url, array $headers = [], $body = null, int $timeout = 20): array
    {
        $res = self::multi([['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body, 'timeout' => $timeout]]);
        return $res[0];
    }

    public static function multi(array $reqs): array
    {
        $mh = curl_multi_init();
        $handles = [];
        $starts = [];
        foreach ($reqs as $key => $r) {
            $ch = curl_init();
            $headers = isset($r['headers']) ? $r['headers'] : [];
            $headers[] = 'User-Agent: Proofhound/' . PH_VERSION;
            $opts = [
                CURLOPT_URL => $r['url'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT => isset($r['timeout']) ? (int) $r['timeout'] : 20,
                CURLOPT_ENCODING => '',
                CURLOPT_HTTPHEADER => $headers,
            ];
            $method = strtoupper(isset($r['method']) ? $r['method'] : 'GET');
            if ($method !== 'GET') {
                $opts[CURLOPT_CUSTOMREQUEST] = $method;
                if (isset($r['body']) && $r['body'] !== null) {
                    $opts[CURLOPT_POSTFIELDS] = is_string($r['body']) ? $r['body'] : json_enc($r['body']);
                }
            }
            curl_setopt_array($ch, $opts);
            curl_multi_add_handle($mh, $ch);
            $handles[$key] = $ch;
            $starts[$key] = microtime(true);
        }

        $running = 0;
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running > 0) {
                curl_multi_select($mh, 0.2);
            }
        } while ($running > 0 && $status === CURLM_OK);

        $out = [];
        foreach ($handles as $key => $ch) {
            $body = curl_multi_getcontent($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            $out[$key] = [
                'status' => $code,
                'body' => is_string($body) ? $body : '',
                'ms' => (int) round((microtime(true) - $starts[$key]) * 1000),
                'error' => $err !== '' ? $err : null,
            ];
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $out;
    }
}
