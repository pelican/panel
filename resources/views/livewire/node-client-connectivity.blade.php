<div
    x-data="{
        status: 'loading',
        async check() {
            try {
                // A normal CORS request: Wings sends CORS headers for the panel, while no-cors requests are
                // blocked by a Cross-Origin-Resource-Policy header that proxies often add.
                const response = await fetch(@js($httpUrl), { signal: AbortSignal.timeout(5000) });

                // Any answer from Wings (usually 401) proves it is reachable, but a gateway error comes
                // from a proxy in front of a Wings that is not running.
                if ([502, 503, 504].includes(response.status)) {
                    throw new Error('gateway error');
                }
            } catch (e) {
                this.status = 'offline';
                return;
            }

            @if ($wsUrl && $wsToken)
                try {
                    await new Promise((resolve, reject) => {
                        const timeout = setTimeout(() => {
                            ws.close();
                            reject(new Error('timeout'));
                        }, 10000);

                        const ws = new WebSocket(@js($wsUrl));

                        ws.onerror = () => {
                            clearTimeout(timeout);
                            ws.close();
                            reject(new Error('ws_error'));
                        };

                        // Wings closes a suspended server's socket with 4409 before auth,
                        // which still proves the websocket reached Wings
                        ws.onclose = (event) => {
                            if (event.code === 4409) {
                                clearTimeout(timeout);
                                resolve();
                            }
                        };

                        ws.onopen = () => {
                            ws.send(JSON.stringify({ event: 'auth', args: [@js($wsToken)] }));
                        };

                        ws.onmessage = (event) => {
                            const data = JSON.parse(event.data);
                            if (data.event === 'auth success') {
                                clearTimeout(timeout);
                                ws.close();
                                resolve();
                            }
                        };
                    });
                    this.status = 'online';
                } catch (e) {
                    this.status = 'warning';
                }
            @else
                this.status = 'online-no-ws';
            @endif
        }
    }"
    x-init="check()"
>
    <div x-show="status === 'loading'" x-cloak>
        {!! $loadingIcon !!}
    </div>
    <div x-show="status === 'offline'" x-cloak>
        {!! $offlineIcon !!}
    </div>
    <div x-show="status === 'online'" x-cloak>
        {!! $onlineIcon !!}
    </div>
    <div x-show="status === 'warning'" x-cloak>
        {!! $warningIcon !!}
    </div>
    <div x-show="status === 'online-no-ws'" x-cloak>
        {!! $onlineNoWsIcon !!}
    </div>
</div>
