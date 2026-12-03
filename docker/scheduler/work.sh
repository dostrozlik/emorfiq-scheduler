#!/bin/sh
# Command of the demo scheduler containers. docker stop signals the whole process group (tini -g): schedule:work
# stops and exits, while the supervisors it started in the background stop their workers and record their runs.
# The container ends as soon as tini's child exits, so this shell waits until no supervisor is left.

trap : TERM INT

php artisan schedule:work
status=$?

while grep -qs 'scheduler:run-tas[k]' /proc/[0-9]*/cmdline; do
    sleep 0.2
done

exit "$status"
