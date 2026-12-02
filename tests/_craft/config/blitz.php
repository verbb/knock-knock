<?php

// Blitz is installed for the Blitz integration tests. Everywhere else it stays inert: it caches nothing and leaves
// cache headers alone.
return [
    'cachingEnabled' => false,
    'defaultCacheControlHeader' => null,
];
