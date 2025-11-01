<?php
declare(strict_types=1);

/*
  search-texture.php

  Uso:
    GET ?q=grass   (o wood, stone, etc.)

  Respuesta:
    JSON: { ok, query, count, results:[ {thumb,title,alt,product_id,details_url,downloads:{small,med,large,xl}} ] }

  Nota:
    Este script NO requiere cURL. Si cURL está disponible lo usa; si no, usa file_get_contents() con headers y timeouts.
*/

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');

mb_internal_encoding('UTF-8');

// =============== Helpers JSON ===============
function json_out($data, int $code=200): void {
  http_response_code($code);
  echo json_encode($data, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
  exit;
}

// =============== HTTP GET (cURL -> fallback streams) ===============
function http_get(string $url, int $timeout=20): array {
  // Devuelve [status:int, headers:array, body:string]
  if (function_exists('curl_init')) {
    $ch = curl_init();
    curl_setopt_array($ch, [
      CURLOPT_URL            => $url,
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_FOLLOWLOCATION => true,
      CURLOPT_MAXREDIRS      => 5,
      CURLOPT_CONNECTTIMEOUT => $timeout,
      CURLOPT_TIMEOUT        => $timeout,
      CURLOPT_SSL_VERIFYPEER => true,
      CURLOPT_SSL_VERIFYHOST => 2,
      CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120 Safari/537.36',
      CURLOPT_HTTPHEADER     => [
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Accept-Language: es-ES,es;q=0.9,en;q=0.8',
        'Cache-Control: no-cache',
        'Pragma: no-cache'
      ],
      CURLOPT_ENCODING       => '', // acepta gzip/deflate
      CURLOPT_HEADER         => true,
    ]);
    $resp = curl_exec($ch);
    if ($resp === false) {
      $err = curl_error($ch);
      $code = curl_errno($ch);
      curl_close($ch);
      throw new RuntimeException("cURL error ($code): $err");
    }
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hdrLen = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $rawHeaders = substr($resp, 0, $hdrLen);
    $body = substr($resp, $hdrLen);
    curl_close($ch);

    $headers = [];
    foreach (preg_split("/\r\n|\n|\r/", $rawHeaders) as $line) {
      $p = strpos($line, ':');
      if ($p !== false) {
        $k = strtolower(trim(substr($line,0,$p)));
        $v = trim(substr($line,$p+1));
        $headers[$k] = $v;
      }
    }
    return [$status, $headers, $body];
  }

  // Fallback streams (no cURL)
  if (!ini_get('allow_url_fopen')) {
    throw new RuntimeException("allow_url_fopen deshabilitado y cURL no disponible.");
  }

  $opts = [
    'http' => [
      'method'  => 'GET',
      'timeout' => $timeout,
      'header'  => implode("\r\n", [
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Accept-Language: es-ES,es;q=0.9,en;q=0.8',
        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120 Safari/537.36',
        'Cache-Control: no-cache',
        'Pragma: no-cache',
        'Accept-Encoding: gzip, deflate'
      ])
    ],
    'ssl' => [
      'verify_peer'      => true,
      'verify_peer_name' => true,
      'allow_self_signed'=> false
    ]
  ];
  $context = stream_context_create($opts);
  $body = @file_get_contents($url, false, $context);
  $status = 0;
  $headers = [];

  // $http_response_header es global
  if (isset($http_response_header) && is_array($http_response_header)) {
    foreach ($http_response_header as $line) {
      if (preg_match('~^HTTP/\S+\s+(\d+)~i', $line, $m)) {
        $status = (int)$m[1];
      } else {
        $p = strpos($line, ':');
        if ($p !== false) {
          $k = strtolower(trim(substr($line,0,$p)));
          $v = trim(substr($line,$p+1));
          $headers[$k] = $v;
        }
      }
    }
  }

  if ($body === false) {
    throw new RuntimeException("HTTP GET falló (streams).");
  }

  // Descomprimir si llegó gzip/deflate
  $enc = $headers['content-encoding'] ?? '';
  if ($enc && stripos($enc, 'gzip') !== false && function_exists('gzdecode')) {
    $dec = @gzdecode($body);
    if ($dec !== false) $body = $dec;
  } elseif ($enc && stripos($enc, 'deflate') !== false && function_exists('gzinflate')) {
    $dec = @gzinflate($body);
    if ($dec !== false) $body = $dec;
  }

  return [$status, $headers, $body];
}

// =============== Parsing ===============
function abs_url(string $path): string {
  $base = 'https://texturelabs.org/';
  if (preg_match('~^https?://~i', $path)) return $path;
  return rtrim($base,'/').'/'.ltrim($path,'/');
}

function parse_results(string $html, int $limit=50): array {
  libxml_use_internal_errors(true);
  $dom = new DOMDocument();
  $htmlUtf8 = mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8');
  @$dom->loadHTML($htmlUtf8);
  $xpath = new DOMXPath($dom);

  $nodes = $xpath->query('//div[contains(@class,"thumbnail-holder")]');
  $out = [];
  if ($nodes === false) return $out;

  foreach ($nodes as $node) {
    if (count($out) >= $limit) break;

    // img principal
    $imgNode = null;
    foreach ($node->getElementsByTagName('img') as $img) {
      $cls = $img->getAttribute('class');
      if (strpos($cls, 'modal-action') !== false) { $imgNode = $img; break; }
    }
    $thumb = $imgNode?->getAttribute('src') ?? '';
    $alt   = $imgNode?->getAttribute('alt') ?? '';

    // título
    $titleNode = $xpath->query('.//div[contains(@class,"texture-title")]', $node)?->item(0);
    $title = $titleNode ? trim(preg_replace('~\s+~',' ', $titleNode->textContent)) : '';

    // product_id
    $productId = '';
    $fold = $xpath->query('.//div[contains(@class,"download-fold")]', $node)?->item(0);
    if ($fold && $fold->hasAttribute('data-product-id')) {
      $productId = $fold->getAttribute('data-product-id');
    } else {
      $p = $xpath->query('.//*[@data-product-id]', $node)?->item(0);
      if ($p && $p->hasAttribute('data-product-id')) $productId = $p->getAttribute('data-product-id');
    }

    // descargas
    $small = $med = $large = $xl = '';
    if ($fold) {
      $spans = $xpath->query('.//span[contains(@class,"productDownloadLink")]', $fold);
      foreach ($spans ?: [] as $span) {
        /** @var DOMElement $span */
        $dataId = $span->getAttribute('data-id');
        $sizeField = $span->getAttribute('data-size-field'); // s_dl, m_dl, l_dl, xl_dl
        $abs = $dataId ? abs_url($dataId) : '';
        switch ($sizeField) {
          case 's_dl':  $small = $abs; break;
          case 'm_dl':  $med   = $abs; break;
          case 'l_dl':  $large = $abs; break;
          case 'xl_dl': $xl    = $abs; break;
        }
      }
    }

    // detalles
    $detailsUrl = '';
    $a = $xpath->query('.//a[contains(@href,"/textures/")]', $node)?->item(0);
    if ($a && $a->hasAttribute('href')) {
      $detailsUrl = $a->getAttribute('href');
      if (!preg_match('~^https?://~i', $detailsUrl)) $detailsUrl = abs_url($detailsUrl);
    }

    $out[] = [
      'thumb'       => $thumb,
      'title'       => $title,
      'alt'         => $alt,
      'product_id'  => $productId,
      'details_url' => $detailsUrl,
      'downloads'   => [
        'small' => $small,
        'med'   => $med,
        'large' => $large,
        'xl'    => $xl,
      ],
    ];
  }

  libxml_clear_errors();
  return $out;
}

// =============== Controller ===============
$q = trim($_GET['q'] ?? $_GET['s'] ?? '');
if ($q === '') json_out(['ok'=>false,'error'=>'Parámetro q vacío.'], 400);

$limit = (int)($_GET['limit'] ?? 50);
if ($limit <= 0) $limit = 50;

// Construimos la URL real (siempre por HTTPS, vía corsproxy)
$encoded = urlencode($q);
$target  = "https://texturelabs.org/?search_type=texture&s={$encoded}";
$url     = "https://corsproxy.io/?url=" . rawurlencode($target);

try {
  [$status, $headers, $body] = http_get($url);

  if ($status < 200 || $status >= 300) {
    json_out(['ok'=>false,'error'=>"HTTP $status en origen",'status'=>$status], 502);
  }

  // parsear
  $results = parse_results($body, $limit);

  json_out([
    'ok'      => true,
    'query'   => $q,
    'count'   => count($results),
    'results' => $results,
  ], 200);

} catch (Throwable $e) {
  json_out(['ok'=>false,'error'=>$e->getMessage()], 500);
}
