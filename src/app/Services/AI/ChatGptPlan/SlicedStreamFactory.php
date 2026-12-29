<?php

namespace App\Services\AI\ChatGptPlan;

use GuzzleHttp\Psr7\HttpFactory;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Makes the body of a live answer return from a read after a few seconds without data, so that
 * its reader can look at the clock. The read_timeout option cannot do that: it also limits the
 * wait for the headers, which a model that thinks first may send late.
 */
final class SlicedStreamFactory implements StreamFactoryInterface
{
    private readonly HttpFactory $factory;

    /** @param  int  $slice  seconds */
    public function __construct(private readonly int $slice)
    {
        $this->factory = new HttpFactory;
    }

    public function createStream(string $content = ''): StreamInterface
    {
        return $this->factory->createStream($content);
    }

    public function createStreamFromFile(string $filename, string $mode = 'r'): StreamInterface
    {
        return $this->factory->createStreamFromFile($filename, $mode);
    }

    public function createStreamFromResource($resource): StreamInterface
    {
        // Changes nothing on a resource that is not a connection
        stream_set_timeout($resource, $this->slice);

        return $this->factory->createStreamFromResource($resource);
    }
}
