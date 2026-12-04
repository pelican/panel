#!/bin/ash -e

if [ "${SKIP_CADDY:-false}" != "true" ]; then
    curl -sf http://localhost/up || exit 1
fi

cgi-fcgi -bind -connect 127.0.0.1:9000 || exit 2

# supervisord gives up on a worker that keeps exiting right after starting, which would stop the queue for good
if [ -S /tmp/supervisor.sock ]; then
    supervisorctl -c /etc/supervisord.conf status queue-worker | grep -qE 'RUNNING|STARTING|BACKOFF' || exit 3
fi

exit 0
