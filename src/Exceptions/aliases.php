<?php

// Registered when Composer's autoloader loads, not through PSR-4: `catch` never autoloads, so an
// alias that is only created on first use would silently not match in code that never used it.
foreach (['ProofAgeException', 'AuthenticationException', 'ValidationException'] as $name) {
    if (! class_exists("ProofAge\\Laravel\\Exceptions\\{$name}", false)) {
        class_alias("ProofAge\\Sdk\\Exceptions\\{$name}", "ProofAge\\Laravel\\Exceptions\\{$name}");
    }
}
