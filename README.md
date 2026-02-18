# Deploying Laravel with Reverb on Sevalla

This guide walks you through adding Laravel Reverb to a Laravel application hosted on Sevalla. By the end, you will have a fully functional WebSocket server running alongside your web application, accessible over a secure `wss://` connection.

**What you will end up with:** a Laravel app with real-time WebSocket support powered by Reverb, deployed as a single Sevalla application with two processes (web + background worker), connected via a TCP proxy.

**Versions used in this guide:**

| Tool           | Version  |
| -------------- | -------- |
| Laravel        | 12.x     |
| Laravel Reverb | 1.x      |
| PHP            | 8.4      |
| FrankenPHP     | latest   |
| Composer       | 2.x      |
| Node.js        | 22.x LTS |

> **Prerequisites:** This guide assumes you have already deployed a Laravel application on Sevalla using the Dockerfile approach. If you have not done that yet, start with a basic Laravel deployment first.

## How Reverb works on Sevalla

Before diving into the steps, it helps to understand the architecture.

Laravel Reverb is a standalone WebSocket server that runs as a long-lived PHP process via `php artisan reverb:start`. On a traditional VPS, you would run this alongside your web server (e.g., Nginx) using Supervisor and configure a reverse proxy for WebSocket traffic.

On Sevalla, the setup is cleaner. Sevalla supports multiple processes per application. You deploy your Laravel app once, and then configure two processes from the same codebase:

1. **Web process** - serves your HTTP application (FrankenPHP on port 8080).
2. **Background worker** - runs `php artisan reverb:start` as a long-lived process.

Sevalla's **TCP proxy** feature then exposes the background worker's WebSocket port to the public internet, giving it a dedicated hostname. This means your frontend clients connect to the Reverb WebSocket server directly over `wss://` without needing to configure any reverse proxy yourself.

The internal communication between your Laravel app and Reverb (for broadcasting events) happens over Sevalla's private network, which is fast and free of bandwidth costs.

## Step 1: Install Reverb locally

From your Laravel project directory, run:

```bash
php artisan install:broadcasting
```

Answer **yes** to all prompts. This command installs the `laravel/reverb` Composer package along with the frontend dependencies (`laravel-echo` and `pusher-js`), and publishes the configuration files.

Behind the scenes, this runs `reverb:install`, which:

- Adds `config/reverb.php` to your project.
- Updates `config/broadcasting.php` with the Reverb driver.
- Adds Reverb environment variables to your `.env` file.
- Installs `laravel-echo` and `pusher-js` via npm.

After installation, check that your `.env` file contains these new variables:

```
BROADCAST_CONNECTION=reverb

REVERB_APP_ID=123456
REVERB_APP_KEY=your-reverb-app-key
REVERB_APP_SECRET=your-reverb-app-secret
REVERB_HOST="localhost"
REVERB_PORT=8080
REVERB_SCHEME=http

VITE_REVERB_APP_KEY="${REVERB_APP_KEY}"
VITE_REVERB_HOST="${REVERB_HOST}"
VITE_REVERB_PORT="${REVERB_PORT}"
VITE_REVERB_SCHEME="${REVERB_SCHEME}"
```

The `REVERB_APP_ID`, `REVERB_APP_KEY`, and `REVERB_APP_SECRET` values were auto-generated during installation. Keep these. They are credentials that the client and server exchange to authenticate WebSocket connections.

## Step 2: Understand the environment variable split

Reverb uses two sets of host/port variables, and confusing them is the most common deployment mistake. Here is how they differ:

**Server variables** (where the Reverb process listens):

|Variable|Purpose|Typical production value|
|---|---|---|
|`REVERB_SERVER_HOST`|The network interface Reverb binds to|`0.0.0.0`|
|`REVERB_SERVER_PORT`|The port Reverb listens on inside the container|`8080`|

**Client variables** (where your Laravel app and frontend send messages):

|Variable|Purpose|Typical production value|
|---|---|---|
|`REVERB_HOST`|The hostname Laravel uses to send broadcast messages|The TCP proxy hostname from Sevalla|
|`REVERB_PORT`|The port for server-to-Reverb communication|`443`|
|`REVERB_SCHEME`|`http` or `https`|`https`|

**Vite variables** (compiled into your frontend JavaScript):

|Variable|Purpose|Typical production value|
|---|---|---|
|`VITE_REVERB_APP_KEY`|The app key the frontend sends during the handshake|Same as `REVERB_APP_KEY`|
|`VITE_REVERB_HOST`|The hostname the browser connects to via WebSocket|The TCP proxy hostname from Sevalla|
|`VITE_REVERB_PORT`|The port the browser connects to|`443`|
|`VITE_REVERB_SCHEME`|`http` or `https`|`https`|

The key takeaway: `REVERB_SERVER_*` controls the actual Reverb daemon. `REVERB_HOST`/`REVERB_PORT` and `VITE_REVERB_*` control how your Laravel app and the browser reach that daemon from outside the container.

## Step 3: Create a broadcast event for testing

To verify the setup end-to-end, create a simple broadcast event:

```bash
php artisan make:event TestBroadcast
```

Edit `app/Events/TestBroadcast.php`:

```php
<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

final class TestBroadcast implements ShouldBroadcast
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    public function __construct(
        public readonly string $message,
    ) {}

    public function broadcastOn(): array
    {
        return [
            new Channel('test-channel'),
        ];
    }
}
```

Add a test route in `routes/web.php`:

```php
use App\Events\TestBroadcast;

Route::get('/broadcast-test', function () {
    TestBroadcast::dispatch('Hello from Reverb at ' . now()->toDateTimeString());

    return response()->json(['status' => 'Event dispatched']);
});
```

> **Note:** This uses `ShouldBroadcast` (queued). If you want the event to fire synchronously without a queue worker, use `ShouldBroadcastNow` instead. For production, the queued approach is better, but it requires a queue worker process. For the purposes of this guide, `ShouldBroadcastNow` is simpler to test with.

## Step 4: Configure the frontend listener

If your application uses Vite, the broadcasting installer already scaffolded `resources/js/echo.js` (or `echo.ts`). Make sure it looks like this:

```javascript
import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

window.Pusher = Pusher;

window.Echo = new Echo({
    broadcaster: 'reverb',
    key: import.meta.env.VITE_REVERB_APP_KEY,
    wsHost: import.meta.env.VITE_REVERB_HOST,
    wsPort: import.meta.env.VITE_REVERB_PORT ?? 80,
    wssPort: import.meta.env.VITE_REVERB_PORT ?? 443,
    forceTLS: (import.meta.env.VITE_REVERB_SCHEME ?? 'https') === 'https',
    enabledTransports: ['ws', 'wss'],
});
```

Then, in a Blade view or JavaScript file, add a listener to verify events arrive:

```javascript
window.Echo.channel('test-channel')
    .listen('TestBroadcast', (event) => {
        console.log('Received broadcast:', event.message);
    });
```

## Step 5: Test locally

Open three terminal windows:

**Terminal 1** - Start the Laravel dev server:

```bash
php artisan serve
```

**Terminal 2** - Start the Reverb WebSocket server:

```bash
php artisan reverb:start --debug
```

The `--debug` flag gives you verbose output so you can see connections and messages flowing through.

You should see output like:

```
Starting server on 0.0.0.0:8080 (localhost)...
```

**Terminal 3** - Build frontend assets:

```bash
npm run dev
```

Now visit `http://localhost:8000` in your browser, open the browser console, and then visit `http://localhost:8000/broadcast-test` in another tab. You should see the broadcast event logged in the console of the first tab.

## Step 6: Update the Dockerfile

Your production Dockerfile needs to support both the web process and the Reverb background worker. Since both processes use the same image, you just need a single Dockerfile. Sevalla runs each process from the same built image but with different start commands.

Here is an updated Dockerfile that handles frontend asset compilation and includes everything Reverb needs:

```dockerfile
FROM node:22-slim AS assets

WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY . .
RUN npm run build

FROM dunglas/frankenphp:php8.4-bookworm

ENV SERVER_NAME=":8080"

RUN install-php-extensions @composer pcntl

WORKDIR /app

COPY . .
COPY --from=assets /app/public/build public/build

RUN composer install \
    --ignore-platform-reqs \
    --optimize-autoloader \
    --prefer-dist \
    --no-interaction \
    --no-progress \
    --no-scripts
```

A few things to note:

- The `pcntl` extension is added because Reverb uses signal handling for graceful shutdown (`SIGTERM`/`SIGINT`). The FrankenPHP base image may already include this, but it is worth being explicit.
- The same image is used for both the web process (FrankenPHP serves HTTP) and the Reverb process (`php artisan reverb:start`). Sevalla lets you define different start commands for each process.

## Step 7: Push and deploy

Commit and push your changes:

```bash
git add .
git commit -m "Add Laravel Reverb broadcasting support"
git push origin main
```

If auto-deploy is enabled, Sevalla will start building immediately. Otherwise, go to **Deployments** and click **Deploy now**.

## Step 8: Add the Reverb background worker

Once the deployment succeeds:

1. Go to your application in the Sevalla dashboard.
2. Navigate to **Processes**.
3. Click **Create new process** then select **Background worker**.
4. Configure the process:
    - **Name:** `reverb` (or any name you prefer).
    - **Custom start command:** `php artisan reverb:start --host=0.0.0.0 --port=8080`
    - **Resource:** Choose a pod size. For most applications, the smallest pod is sufficient since Reverb is lightweight. A single Reverb server can handle thousands of concurrent WebSocket connections.
5. Click **Create process**.

Sevalla will deploy the background worker using the same container image as your web process but running the Reverb start command instead of FrankenPHP.

> **Tip:** The `--host=0.0.0.0` flag is essential. Without it, Reverb binds to `127.0.0.1` and the TCP proxy will not be able to reach it.

## Step 9: Create a TCP proxy for WebSocket access

The Reverb background worker is now running, but it is not publicly accessible yet. You need to expose it via a TCP proxy.

1. In the Sevalla dashboard, go to **Networking**.
2. Under **TCP proxy**, click **Create TCP proxy**.
3. Select the **reverb** background worker process.
4. Enter port **8080** (the port Reverb is listening on).
5. Click **Create TCP proxy**.

Sevalla will assign a public hostname to the TCP proxy. It will look something like:

```
tcp-reverb-abc123-a1b2c3.sevalla.app
```

Copy this hostname. You will need it for the environment variables in the next step.

> **Important:** The TCP proxy provides a `wss://` (TLS-encrypted) connection automatically. Sevalla handles the TLS termination for you.

## Step 10: Update environment variables for production

Go to **Environment variables** in your Sevalla application dashboard and add or update the following:

|Key|Value|Build|Runtime|
|---|---|:-:|:-:|
|`BROADCAST_CONNECTION`|`reverb`|No|Yes|
|`REVERB_APP_ID`|(use the value from your `.env`)|Yes|Yes|
|`REVERB_APP_KEY`|(use the value from your `.env`)|Yes|Yes|
|`REVERB_APP_SECRET`|(use the value from your `.env`)|No|Yes|
|`REVERB_SERVER_HOST`|`0.0.0.0`|No|Yes|
|`REVERB_SERVER_PORT`|`8080`|No|Yes|
|`REVERB_HOST`|`tcp-reverb-abc123-a1b2c3.sevalla.app`|Yes|Yes|
|`REVERB_PORT`|`443`|Yes|Yes|
|`REVERB_SCHEME`|`https`|Yes|Yes|
|`VITE_REVERB_APP_KEY`|(same as `REVERB_APP_KEY`)|Yes|No|
|`VITE_REVERB_HOST`|`tcp-reverb-abc123-a1b2c3.sevalla.app`|Yes|No|
|`VITE_REVERB_PORT`|`443`|Yes|No|
|`VITE_REVERB_SCHEME`|`https`|Yes|No|

Replace `tcp-reverb-abc123-a1b2c3.sevalla.app` with the actual hostname Sevalla assigned to your TCP proxy.

The `VITE_*` variables must be available during build time because Vite inlines them into the compiled JavaScript bundle. The `REVERB_APP_SECRET` only needs to be available at runtime because it is used server-side.

`REVERB_HOST` and `REVERB_PORT` are marked available at both build and runtime. At build time, they are needed if you reference them in config caching. At runtime, they tell your Laravel app where to send broadcast messages to the Reverb server.

After saving the environment variables, trigger a new deployment so the frontend assets are rebuilt with the correct `VITE_*` values.

## Step 11: Configure allowed origins

By default, Reverb accepts connections from any origin (`*`). For production, you should restrict this to your application's domain.

In `config/reverb.php`, find the `allowed_origins` array inside the `apps` section:

```php
'allowed_origins' => [
    env('APP_URL', 'http://localhost'),
],
```

Or set it to `['*']` during testing, then lock it down before going live.

Make sure your `APP_URL` environment variable on Sevalla matches your production domain (e.g., `https://myapp.example.com`).

## Step 12: Verify the deployment

1. Visit your application at its Sevalla URL.
2. Open the browser developer tools and go to the **Console** tab.
3. Check for a successful WebSocket connection. You should see Echo connecting without errors.
4. In a separate tab, visit `/broadcast-test`.
5. Switch back to the first tab and confirm the broadcast event appeared in the console.

If the WebSocket connection fails, check these common issues:

- **Connection refused:** Make sure the TCP proxy is set up and pointing to the correct background worker process on port 8080.
- **401 Unauthorized:** The `REVERB_APP_KEY` on the frontend does not match the `REVERB_APP_KEY` on the server. Double-check that `VITE_REVERB_APP_KEY` and `REVERB_APP_KEY` have the same value.
- **Mixed content error:** Your app is served over HTTPS but the WebSocket is trying to connect over `ws://` instead of `wss://`. Set `VITE_REVERB_SCHEME=https` and redeploy.
- **Events not arriving:** If you are using `ShouldBroadcast` (queued), make sure you have a queue worker running. Either add another background worker process with the command `php artisan queue:work` or switch to `ShouldBroadcastNow` for synchronous broadcasting.

## Architecture overview

Here is the final architecture on Sevalla:

```
Browser (wss://tcp-reverb-xxx.sevalla.app:443)
    |
    v
[Sevalla TCP Proxy] ---> [Background Worker: php artisan reverb:start]
                              ^
                              | (internal, private network)
                              |
[Web Process: FrankenPHP] ----+
    ^
    |
Browser (https://myapp.sevalla.app)
```

Your web application handles HTTP requests through FrankenPHP. When your application code dispatches a broadcast event, Laravel sends it to the Reverb server over the private network. Reverb then pushes the event to all connected WebSocket clients.

The browser maintains two connections: an HTTPS connection to the web process for page loads and API calls, and a WSS connection to the Reverb background worker (via the TCP proxy) for real-time events.

## Production considerations

### Graceful shutdown

Reverb handles `SIGTERM` gracefully by default. When Sevalla deploys a new version, it sends `SIGTERM` to the old container. Reverb will stop accepting new connections and allow existing connections to drain before shutting down. No additional configuration is needed.

### Scaling Reverb horizontally

By default, Reverb runs as a single process, which can handle thousands of concurrent connections. If you need to scale beyond a single instance, Reverb supports horizontal scaling via Redis.

To enable it, provision a Redis database on Sevalla (in the same region as your application) and set these additional environment variables:

|Key|Value|
|---|---|
|`REVERB_SCALING_ENABLED`|`true`|
|`REVERB_SCALING_CHANNEL`|`reverb`|

Then connect your Redis database to the application via Sevalla's private networking. The Redis connection details will be auto-populated as environment variables.

With scaling enabled, you can increase the horizontal instance count of the `reverb` background worker in the Sevalla dashboard. Each instance will coordinate through Redis to share channel and connection state.

### Connection limits

Each WebSocket connection consumes a file descriptor. The default `stream_select` event loop in PHP is limited to about 1,024 concurrent connections. If you expect to exceed this, install the `ext-uv` PHP extension. Reverb will automatically switch to the `ext-uv` powered event loop when it is available. To include it in your Dockerfile:

```dockerfile
RUN install-php-extensions @composer pcntl uv
```

### Queue worker for broadcast events

If your events implement `ShouldBroadcast` (not `ShouldBroadcastNow`), they are dispatched to a queue. You need a queue worker process to process them. Add another background worker on Sevalla:

- **Name:** `queue-worker`
- **Start command:** `php artisan queue:work --sleep=3 --tries=3 --max-time=3600`

For production workloads, consider using Redis as your queue driver for better performance and reliability.