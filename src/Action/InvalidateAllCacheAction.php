<?php

namespace App\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use App\Domain\Request\Repository\RequestCacheRepository;
use App\Utils\Security\PurgeSignature;

use SlimSession\Helper as SessionHelper;

final class InvalidateAllCacheAction
{

    public $repository;

    public function __construct(RequestCacheRepository $repository) {
        $this->repository = $repository;
    }

    public function __invoke(
        ServerRequestInterface $request, 
        ResponseInterface $response
    ): ResponseInterface {

        // B39: only the cacheservice (signed) or someone with this site's API key
        if (!PurgeSignature::allowed($_SERVER, array(), $_ENV['YN_API_KEY'] ?? null)) {
            $response->getBody()->write((string)json_encode(array("success" => false)));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
        }

        $result = $this->repository->invalidateAllCache();
 
        $response->getBody()->write((string)json_encode(array("success" => $result)));

        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus(200);
        
    }
}