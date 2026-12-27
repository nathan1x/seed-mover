#!/bin/bash
exec /usr/bin/php "$(dirname "$(readlink -f "$0")")/engine.php" before
