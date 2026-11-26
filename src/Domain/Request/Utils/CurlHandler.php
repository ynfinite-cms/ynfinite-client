<?php

namespace App\Domain\Request\Utils;

use App\Exception\YnfiniteException;
use Curl;

final class CurlHandler
{
    public $settings;
    public $uploadFiles;
    public $ch;
    public $path;
    public $url;
    public $headers;


    public function __construct($settings) {
        $this->settings = $settings;
        $this->uploadFiles = array();
        $this->ch = new Curl\Curl();
        $this->path = "";
        $this->url = "";

        $cookieArray = array();
        foreach ($_COOKIE as $key => $cookie) {
            $this->ch->setCookie($key, $cookie);
        }


        if ($this->settings["dev"] === 'true') {
            $this->ch->setOpt(CURLOPT_SSL_VERIFYPEER, false);
            $this->ch->setOpt(CURLOPT_SSL_VERIFYHOST, false);
        }
    
    }

    public function addHeader($key, $value)
    {
        $this->headers[$key] = $value;
    }

    public function addUploadFiles($files) {
        $this->uploadFiles = $files;
    }

    private function buildServiceUrl($service)
    {
        $host = $service['host'];
        $port = (int)$service['port'];

        $controller = $service['controller'];

        // $protocol = $uri->getScheme();
        // $domain = $uri->getHost();
        // $queryParams = $uri->getQuery();

        if ($port !== 80 && $port !== 443) {
            $host = $host . ':' . $port;
        }

        $url = $host . $controller;
        return $url;
    }

    public function setUrl($service, $path) {

        $url = $this->buildServiceUrl($service);
        $this->path = $path;
        $this->url = $url;
        
        // $this->ch->setOpt(CURLOPT_URL, $url);
        $this->ch->setOpt(CURLOPT_PORT, $service["port"]);
        
    }

    public function exec($postBody) {       
        // $this->ch->setHeader("Content-Type", "multipart/form-data");
        foreach ($this->headers as $key => $header) {
            $this->ch->setHeader($key,$header);
        }

        $this->ch->setOpt(CURLOPT_HEADER, 1);
        $this->ch->setOpt(CURLINFO_HEADER_OUT, true);
        // Performance program step 50: accept every encoding this curl can decode (brotli, gzip); curl decodes it.
        // The answer of a page is 0.5-3 MB of JSON, about 55-100 KB compressed.
        $this->ch->setOpt(CURLOPT_ENCODING, '');
        
        $this->ch->post($this->url, $postBody);

        $response = $this->ch->getResponse();
        $header_size = curl_getinfo($this->ch->curl, CURLINFO_HEADER_SIZE);
        $body = substr($response, $header_size);
        $httpCode = $this->ch->getHttpStatus();

        $info = curl_getinfo($this->ch->curl);
        \App\Utils\Performance\Timing::add('api', ($info['total_time'] ?? 0) * 1000);
        \App\Utils\Performance\Timing::add('api-connect', (($info['appconnect_time'] ?? 0) ?: ($info['connect_time'] ?? 0)) * 1000);
        \App\Utils\Performance\Timing::add('api-wait', max(0, (($info['starttransfer_time'] ?? 0) - (($info['pretransfer_time'] ?? 0))) * 1000));

        return array("body" => $body, "statusCode" => $httpCode, "headers" => self::parseHeaders(substr($response, 0, $header_size)));
    }

    /** The headers of the last response (lower-case names; with redirects or 100-continue the last block) */
    private static function parseHeaders(string $block): array
    {
        $headers = array();
        $blocks = preg_split("/\r?\n\r?\n/", trim($block));
        $last = end($blocks);
        foreach (preg_split("/\r?\n/", (string) $last) as $line) {
            $pieces = explode(':', $line, 2);
            if (count($pieces) === 2) {
                $headers[strtolower(trim($pieces[0]))] = trim($pieces[1]);
            }
        }
        return $headers;
    }
}