---
name: iq-stream-integration
description: Wire the iq-stream/iq-stream-php library into a PHP application so an AI agent's answer streams from the backend to the browser through an IQ-Stream server. Use when the user asks to add IQ-Stream, stream an agent/LLM answer to the browser with iq-stream, mint IQ-Stream tickets or tokens, or connect an agentic framework (Neuron AI, Prism, LLPhant, Laravel AI, OpenAI/Anthropic SDKs, a custom loop...) to IQ-Stream.
---

# Integrating IQ-Stream in a PHP application

IQ-Stream relays an AI agent's answer from the backend to the browser over Server-Sent Events. The PHP library (`iq-stream/iq-stream-php`, namespace `IQStream\`) is the backend half: it mints the tickets browsers subscribe with, and publishes the answer as the model generates it.

This skill teaches the moving parts and the rules that must hold. **The shape of the integration is yours to decide**: read the application first and fit each part into the conventions it already has (its framework, container, routing, queue, frontend stack and agent framework). Do not import patterns from another framework when the app has its own.

## The flow, in one picture

```
Browser ──POST /chat──▶ Request handler ──▶ $iq->ticket()         (mint a stream + its subscribe token)
   ▲                         │  └─ hands the stream id to ──▶ Background worker
   │                         └─ returns the ticket JSON           │
   │                                                              ▼
   └──── EventSource(ticket.url) ◀── IQ-Stream server ◀── $iq->publisher($id)->send(chunk)...->close()
```

Three pieces of code, usually in three places:

1. **Mint**: the request that starts the chat makes a ticket (a new stream id + a short-lived subscribe token).
2. **Pass**: the ticket goes to the browser; the stream id goes to whatever runs the agent.
3. **Publish**: the agent's process opens a publisher on that stream id, sends each chunk, and closes it.

## Before writing code: survey the app

Find out, and let the answers drive the design:

- **Framework and DI**: where are singletons/services registered? Where does config read env vars?
- **Background execution**: is there a queue (Laravel queues, Symfony Messenger, a custom worker, a console command)? The publisher must live in a process that lasts as long as the answer.
- **Chat entry point**: which route/controller/action starts an agent run today? What does it return?
- **Frontend**: plain JS, a SPA (React/Vue/Svelte...), Livewire/Inertia/Turbo, server-rendered templates? How does the page get data from the backend today?
- **Agent framework**: how does it expose streaming output (generator, callback, event listener, observer)? What do chunks look like (text deltas, tool-call events, usage, final message)?
- **Persistence**: where is the conversation/answer saved? The stream is transient; the saved answer is the source of truth after it ends.

If something essential is ambiguous (e.g. no queue exists and you'd need to add one), ask the user rather than guess.

## 1. Install and configure the client

```bash
composer require iq-stream/iq-stream-php
```

PHP 8.1+, no dependencies; `https://` servers need the `openssl` extension.

Configuration lives in the environment:

```dotenv
IQ_STREAM_URL=https://<region>.iq-stream.dev      # how the BACKEND reaches the server
IQ_STREAM_APP_KEY=my-app
IQ_STREAM_APP_SECRET=a-secret-of-at-least-32-bytes
# IQ_STREAM_PUBLIC_URL=https://stream.example.com  # only if browsers reach the server at another address
```

```php
use IQStream\IQClient;

$iq = IQClient::fromEnvironment();
// or explicitly:
$iq = new IQClient($url, new \IQStream\Credentials($appKey, $appSecret), publicUrl: $publicUrl);
```

- Register **one** `IQClient` in the app's container/service layer, built from the app's config system (prefer the app's config files over raw `getenv` if the framework caches config). It holds no connection until it needs one, so it's cheap to construct.
- Add the variables to `.env.example` (or equivalent) without real values. **Never** commit the secret, and never send it to the browser.
- Private CA: `IQClient::fromEnvironment(tls: new \IQStream\Transport\TlsOptions(caFile: '/path/to/ca.pem'))`.

## 2. Mint the ticket and pass it on

In the request that starts the agent run:

```php
$ticket = $iq->ticket();                 // new random StreamId + subscribe token (TTL 3600s by default)
$streamId = $ticket->streamId->value;    // a string: hand THIS to the background worker

// start the agent in the background with $streamId (queue job, message, command...)

return $ticket;                          // JsonSerializable: {"streamId","token","url","expiresAt"}
```

Rules:

- **One stream per answer.** Never reuse a stream id for a second answer. A new user message ⇒ a new ticket.
- **Pass the stream id, not the ticket**, to the worker. The worker needs only the id; the token is the browser's.
- The ticket serializes to camelCase JSON ready for the browser client. Return it in whatever way the app already talks to its frontend: a JSON response, a prop in an Inertia/Livewire response, a data attribute in a rendered template, etc.
- Need a fresh token for an existing stream (page reload, token expired)? `$iq->ticket(new StreamId($id))` re-issues one for the same stream. Check the user owns that conversation first: a ticket is a read capability.
- `ttl:` shortens/lengthens token life; the server refuses more than its maximum (3600s by default).
- If the job may sit in a queue for a while before running, call `$iq->reserve($ticket->streamId)` right after minting, so the server waits on the stream's idle timeout instead of its shorter pending timeout.
- Store the stream id with the conversation/message record if the UI may need to resubscribe or show status later.

Authorization of *who may start a chat* is the app's job: put the ticket-minting endpoint behind the app's existing auth/CSRF/rate-limiting.

## 3. Subscribe in the browser

The `url` in the ticket already contains the token. Either use the official client:

```bash
npm install @iq-stream/iq-stream
```

```js
import { subscribe } from '@iq-stream/iq-stream/client';

subscribe(ticket.url, {
  onFrame: (frame) => render(JSON.parse(frame.data)),   // frame.event holds the event name, if you sent one
  onClose: (outcome) => {
    // outcome.type: the stream ended, failed, or is 'gone' (the page missed part of it)
    if (outcome.type === 'gone') reloadAnswerFromBackend();
  },
});
```

or a plain `new EventSource(ticket.url)`. The server sends `iq:end` / `iq:fail` events when the stream closes (event names with a colon are reserved for the server).

Fit this into the frontend the app actually has: a hook/composable in a SPA, an Alpine/Stimulus controller, a vanilla module. The browser can subscribe before or after the agent starts: the server replays what it missed until the stream closes.

## 4. Connect the agent framework (the publisher)

Inside the background worker, around the agent framework's streaming output:

```php
use IQStream\StreamId;
use IQStream\Exceptions\IQError;

$publisher = $iq->publisher(new StreamId($streamId));   // connection opens now

try {
    foreach ($agentStreamingOutput as $chunk) {
        $publisher->send(json_encode($chunk));            // one SSE event, delivered at once
    }
    $publisher->close();                                  // browser receives iq:end
} catch (IQError $e) {
    // streaming failed: the browser has already been told (iq:fail) when the server was reachable.
    // Decide what that means for the app: usually log it and let the agent finish without streaming.
}
```

How to adapt it to the framework:

- **Generator/iterator API** (`foreach ($agent->stream(...) as $chunk)`): loop and `send()` as above. If you can express the whole answer as a generator of strings, `$iq->publish(new StreamId($id), $generator)` sends everything and closes (with `fail` if the generator throws).
- **Callback/listener/observer API**: create the publisher before the run, call `$publisher->send()` from the callback, and `close()` after the run returns. Make sure the publisher is reachable from the callback (closure `use`, injected listener, etc.).
- **Choose the payload deliberately.** Send what the UI needs to render, as JSON strings. Typical choices: text deltas, tool-call start/finish, a final message/usage summary. Use the optional event name to separate kinds — `$publisher->send($json, 'tool_call')` — names are 1–64 chars of `A-Za-z0-9_.-`. Don't forward the framework's internal objects blindly; map them to a small, stable shape that the frontend contract defines.
- **Frame size**: one frame is limited (64 KiB by default). An oversized frame throws `FrameTooLarge` immediately and the publisher stays alive, so split or truncate large tool outputs. `$publisher->frameSize($data)` tells you the wire size beforehand.
- **Long tool calls** are fine: the next `send()` resumes the stream transparently. For silences over ~3 minutes, call `$publisher->keepalive()` periodically (e.g. from a tool-progress hook) or the stream closes.
- **Persist the final answer** through the app's normal path as well. The stream is for live display; the browser falls back to the saved answer when `onClose` reports `gone` or on later page loads.

### Failure handling

- `send()` and `close()` throw `IQStream\Exceptions\IQError` (with `->status`, `->errorCode`, `->streamId`) once the publisher gives up; every later call throws too. The library never logs: catch it where the app decides policy.
- If the worker dies before closing, close the stream from its failure handler (queue `failed()` hook, Messenger failure listener, `finally` block...) so the browser hears about it at once:

  ```php
  $iq->closeStream(new StreamId($streamId));   // Outcome::Fail by default; no-op if already closed
  ```

- A publisher that is garbage-collected without `close()` closes the stream with `fail` automatically, but don't rely on that in long-lived workers: close explicitly.
- `close(Outcome::Fail)` is how the app itself signals that the answer failed (e.g. the model errored).

### Short answers

`close()` holds the stream open for at least 3 seconds so a browser subscribing just after a fast answer still gets it. Keep that default unless the app has a reason not to. Publisher behaviour is configured once, on the client: `IQClient::fromEnvironment(options: new \IQStream\PublisherOptions(minOpen: 0))` (the same `options:` argument exists on the constructor). `PublisherOptions` also sets `maxFrameBytes` and the retry budgets.

## Rules that must always hold

- The app secret and `IQClient` stay on the backend. The browser only ever sees a ticket.
- Never log tokens or ticket URLs (they grant read access to the answer).
- Don't run the publisher inside a short web request that the server may kill or buffer; use the app's background execution. If the app genuinely has none, explain the trade-off to the user before choosing.
- One stream id per answer; the id is created by `ticket()` (or `StreamId::random()`), never derived from user input.
- Don't add a second HTTP client, SSE endpoint, or polling mechanism alongside IQ-Stream: it replaces them for live answers.

## Verify the integration

1. Start a chat via the app; capture the returned ticket.
2. `curl -N "<ticket.url>"` — chunks should appear as the agent generates them, ending with an `iq:end` event.
3. Load the page: the answer renders progressively; a reload mid-stream re-subscribes and catches up (if you implemented re-issuing tickets).
4. Kill the worker mid-answer: the browser should receive a failure promptly (via `closeStream` in the failure handler).
5. Run the app's existing test suite and static analysis; add tests around the new endpoint and job in the app's style (mock `IQClient` or point it at a test server).
