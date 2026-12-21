# Server-side rendering for NGS components

**Status:** Proposed. The first implementation should render and hydrate one
public, read-only component inside an existing PHP page.

## Current rendering path

- The PHP [component streamer](../src/util/NgsComponentStreamer.php) locates a
  `.component.tpl` file and renders it with Smarty. The bundled
  [legacy browser component](../src/web/js/ngs-component/src/AbstractComponentLoad.js)
  mounts Vue and loads the component data in the browser.
- The local `@naghashyan/ngs-front-core` 0.1.1 checkout provides the load and
  component lifecycle, native Web Component inputs, model hydration, and the
  browser renderer. Its `VueLoadRenderer` creates an app and mounts it to the
  load's render root. `AbstractLoad` can be imported on the server, but
  connecting and mounting the element require a DOM.
- The local `@naghashyan/ngs-front-vite` 0.1.1 checkout generates route metadata
  and runtime module and template loaders. Use its package discovery and
  asset handling as the starting point for the SSR build.

## Proposed rendering path

PHP continues to route the request, authorize the load, prepare view data,
and own the response status, headers, and Smarty page layout. For a component
explicitly enabled for SSR, PHP sends its registered component ID and public
view props to an internal Node renderer. Node renders the Vue view with
`renderToString()`. PHP places that markup and the matching initial state into
the page. The browser uses `createSSRApp()` to hydrate the existing elements
and front-core continues to handle navigation, actions, and later updates.

```mermaid
sequenceDiagram
    participant B as Browser
    participant P as PHP route and load
    participant N as Node Vue renderer
    B->>P: Initial page request
    P->>P: Authorize and prepare view props
    P->>N: Render registered component with view props
    N-->>P: HTML and build ID
    P-->>B: Smarty page with HTML, initial state, and assets
    B->>B: Hydrate the existing component markup
    B->>P: Later action or load request
```

| Owner | Responsibility |
| --- | --- |
| PHP framework | Select the opted-in component after authorization, provide only the fields needed by the view, call the renderer with a bounded timeout, and render the page or its client fallback. |
| Front-core | Support an explicit first-render hydration path that preserves the existing root, seeds the model from the initial props, and completes the normal load lifecycle. Reuse the current browser mount path for later loads and fallback. |
| Front-vite | Build the client and server from the same view definitions, generate a server-side component registry, and publish the client asset manifest alongside the matching server build. |
| Application | Choose eligible components, define their public props, and provide Vue views that can run in Node and in the browser. |

The initial contract needs a component ID, an instance ID unique within the
page, and serializable view props. The renderer returns HTML and its build ID.
PHP supplies the same props to the browser and uses the client manifest from
that build. The Node bundle stays private. Vite's client manifest supplies the
public entry scripts and stylesheets.

The server registry maps approved component IDs to built views. It never uses
request data as a template, file path, or import specifier. The renderer gets
no session cookie or authorization header. Serialize browser-visible state as
HTML-safe JSON. Create each Vue app and any Pinia store per render, and keep
request data outside the browser runtime singleton.

## First implementation

1. Choose one public component with a small JSON payload, such as an item
   card. Define its view as a Vue component shared by both builds. Render it
   in light DOM inside an explicitly opted-in Smarty page.
2. Build matching server and client entries. Expose the server bundle through
   an internal render service and let PHP select the view using a configured
   ID. Keep the current PHP route, data provider, and response status.
3. Add the front-core hydration path. Claim the server-rendered root before
   client rendering can replace it. Feed the initial props into the load
   model before Vue mounts so the first render skips the duplicate data
   request. Preserve the order of initialization, nested-load completion,
   after-load events, and unload cleanup.
4. On renderer errors, timeouts, or a mismatched build, return the existing
   client-rendered page. Use the same load data where available. Keep current
   JSON/AJAX responses and legacy `.component.tpl` routes during the rollout.

Start with public pages before expanding to authenticated modules. Address
the existing access-denied fallthrough before using an SSR route for
protected content. Use the legacy mount path for Shadow DOM components until
an explicit plan covers declarative shadow roots, styling, and nested
component hydration. Apply the same runtime-template trust rules during
client navigation that front-core uses today.

SSR HTML and initial state are rendered per request in the pilot. Keep serving
versioned static assets through the CDN. Any subsequent shared HTML cache must
have an explicit public-data policy and vary by build, module, route,
locale, and relevant inputs. The Smarty compiled-template cache and public
fragment cache are available independently.

## Acceptance checks

- With JavaScript disabled, a direct request shows the pilot component's
  meaningful content and preserves the PHP status and headers.
- With JavaScript enabled, Vue reuses the server DOM, the component responds
  to interaction, and the initial PHP data load runs once. No hydration
  mismatch appears.
- Client navigation, back/forward, nested loads, and unload behave as before.
- Missing renderer, timeout, and mixed build versions use client rendering
  without affecting JSON API responses. Concurrent renders keep their props
  and stores isolated.
- Both release bundles pass from a clean install. Confirm matching build IDs,
  CSS on first paint, and correct asset URLs when the CDN is enabled.

## Feasibility check

An isolated fixture using the checked-out Vite 8.1.5 and Vue dependencies
produced client and server bundles. Node rendered two separate prop sets, and
headless Chrome retained the original server-rendered button when hydrating
and handled its click with no browser warnings. The fixture verified Vue and
Vite mechanics. The PHP render adapter and front-core lifecycle integration
are implementation work for the first milestone.

## References

- [Vue SSR guide](https://vuejs.org/guide/scaling-up/ssr.html)
- [Vite SSR guide](https://vite.dev/guide/ssr.html)
- [Vite backend integration](https://vite.dev/guide/backend-integration.html)
