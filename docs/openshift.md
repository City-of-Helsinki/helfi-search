# Running on OpenShift

An overview of what the service needs on OpenShift. For probes, replicas and
other details, see [Deployment (OpenShift)](../README.md#deployment-openshift)
in the README.

![A hel.fi site sends POST /webhook to the webhook, which adds the change to the Redis queue; workers apply the queued changes to Elasticsearch, and the full crawl indexes into Elasticsearch too.](architecture.svg)

## Components

One PHP application, built into two images: `webhook` and `worker`.

| Component | Runs as | Image | Command |
|---|---|---|---|
| Webhook: queues change notifications from the sites | Deployment, Service and Route | webhook | Image default (FrankenPHP on port 8080) |
| Worker: reindexes the queued changes | Deployment | worker | Image default (`php /app/bin/console app:worker`) |
| Setup: creates missing indexes | Job or init container, on every deployment | worker | `php /app/bin/console app:setup` |
| Full crawl: crawls every site, removes deleted pages | Nightly CronJob | worker | `php /app/bin/console app:crawl --site=$(JOB_COMPLETION_INDEX)` |

The full crawl is the only scheduled job; it also does the daily clean-up.

### The full crawl as an indexed Job

The CronJob runs an indexed Job with one pod per site. Kubernetes sets
`JOB_COMPLETION_INDEX` in each pod (0, 1, 2, …), and `--site=<n>` crawls the
nth site in `config/crawler.yml`:

```yaml
spec:
  completionMode: Indexed
  completions: 2        # the number of sites in crawler.yml
  parallelism: 2
  template:
    spec:
      containers:
        - name: crawl
          command: ["php", "/app/bin/console", "app:crawl", "--site=$(JOB_COMPLETION_INDEX)"]
```

- Keep `completions` equal to the number of sites in `crawler.yml`.
- `$(...)` is expanded by Kubernetes. Inside `sh -c`, use
  `${JOB_COMPLETION_INDEX}` instead.
- Without an indexed Job, `app:crawl` with no `--site` crawls every site in
  one pod.

## Technologies

- **PHP 8.5, Symfony 7.4**: the application.
- **FrankenPHP**: the webhook's web server.
- **Elastic Open Crawler** (JRuby): fetches the pages, in the worker image.
- **Redis** (Sentinel or a single server): the queue, the only shared state.
- **Elasticsearch** (external): the search index and the embedding cache.
- **OpenAI or Azure OpenAI** (external): embeddings.
- **Base images** from
  [City-of-Helsinki/drupal-docker-images](https://github.com/City-of-Helsinki/drupal-docker-images)
  (`helfi-search/`). `DOCKER_BUILD_TAG` selects the tag: `dev` in testing and
  staging, `latest` in production.

## Requirements

- **Secrets**: the webhook token, Elasticsearch credentials, OpenAI API key,
  Redis password.
- **Network**: the webhook needs Redis. The worker and the crawl need Redis,
  Elasticsearch, OpenAI, and the hel.fi sites.
- **Security**: the images run as any non-root user, under the default
  `restricted` SCC. No volumes are needed.
- **Memory**: the crawler runs on the JVM, so the worker and crawl pods need
  much more memory than the webhook.

## Operations

- **Logs**: stderr.
- **Health**: `GET /health` and `GET /status` on the webhook.
- **Failed changes**: `php /app/bin/console app:queue` in a worker pod lists
  them; add `--retry-failed` to queue them again.
