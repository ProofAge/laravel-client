<?php

namespace ProofAge\Laravel\Exceptions;

// At run time this name is an alias of the SDK class (src/Exceptions/aliases.php). The declaration
// below never runs; it is here so that PHPStan, Psalm and IDEs resolve the name.
if (false) {
    /**
     * @deprecated since 0.7.0, removed in 2.0. The same class as ProofAge\Sdk\Exceptions\AuthenticationException: catch that name.
     */
    class AuthenticationException extends \ProofAge\Sdk\Exceptions\AuthenticationException {}
}
