<?php

namespace App\Services\Brain\Tools\Data;

/** What is known about a tool server before it is connected. */
final readonly class ProbeResult
{
    /**
     * @param  'oauth'|'token'|'none'  $auth  how the server wants NetSendo to sign in
     * @param  ?string  $serverName  known only when the server answers without a login
     * @param  list<string>  $scopes  the permissions the server announces
     * @param  bool  $canRegister  whether NetSendo can register itself as a client
     * @param  ?string  $resourceMetadataUrl  also in $authServer, which is stored with the connection
     * @param  array{}|array{issuer: string, revocation_endpoint: ?string, grant_types_supported: list<string>, resource_metadata_url: ?string}  $authServer
     */
    public function __construct(
        public string $url,
        public string $auth,
        public ?string $serverName = null,
        public array $scopes = [],
        public bool $canRegister = false,
        public ?string $resourceMetadataUrl = null,
        public array $authServer = [],
    ) {
    }
}
