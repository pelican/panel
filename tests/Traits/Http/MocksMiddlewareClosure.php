<?php

namespace App\Tests\Traits\Http;

use Closure;
use Illuminate\Http\Request;

trait MocksMiddlewareClosure
{
    /**
     * Provide a closure to be used when validating that the response from the middleware
     * is the same request object we passed into it.
     */
    protected function getClosureAssertions(): Closure
    {
        throw_if(is_null($this->request), new \BadFunctionCallException('Calling getClosureAssertions without defining a request object is not supported.'));

        return function ($response): void {
            $this->assertInstanceOf(Request::class, $response);
            $this->assertSame($this->request, $response);
        };
    }
}
