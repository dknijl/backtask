<?php

// Start a fresh process group. The built-in HTTP server and schedule:work can both fork.
if (!posix_setpgid(0, 0)) {
    fwrite(STDERR, "Unable to isolate local service process.\n");
    exit(1);
}
pcntl_exec(PHP_BINARY, array_slice($argv, 1));
fwrite(STDERR, "Unable to execute local PHP service.\n");
exit(1);
