# Running on OpenShift

A high-level overview of what the service needs on OpenShift: the components,
the technologies they use, and how they connect. For the resource-level
details (probes, replicas, commands), see
[Deployment (OpenShift)](../README.md#deployment-openshift) in the README.

![A hel.fi site sends POST /webhook to the webhook, which adds the change to the Redis queue; workers apply the queued changes to Elasticsearch, and the full crawl indexes into Elasticsearch too.](architecture.svg)

## Components

| Component | What it does | Runs as |
|---|---|---|
| Webhook | Receives change notifications from the hel.fi sites and adds them to the queue. | A Deployment behind a Service and a Route (HTTP). |
| Worker | Takes changes from the queue, recrawls the changed pages, and updates the search index. | A Deployment that runs all the time. |
| Full crawl | Crawls every site, one site per pod, and removes pages that no longer exist. | A nightly CronJob (an indexed Job). |
| Setup | Creates the Elasticsearch indexes that are missing. | A Job or an init container, on every deployment. |

All of them are one PHP application, built into two images: the webhook image,
and the worker image, which the worker, the full crawl and the setup share.

## Entrypoints

| Component | Image | Command |
|---|---|---|
| Webhook | webhook | The image's default: FrankenPHP serves `public/index.php` on port 8080. No command needed. |
| Worker | worker | The image's default: `php /app/bin/console app:worker`. Keeps running. |
| Setup | worker | `php /app/bin/console app:setup`. Exits when done; run it on every deployment, before the worker and the crawl start. |

## Scheduled jobs

| Job | Schedule | Command |
|---|---|---|
| Full crawl | Nightly | `php /app/bin/console app:crawl --site=$(JOB_COMPLETION_INDEX)`, as an indexed Job: `completionMode: Indexed`, `completions` the number of sites in `config/crawler.yml`, `parallelism` e.g. 3. Each pod crawls one site. |

That's the only scheduled job. The clean-up (unused vectors, old deletion
records, indexes left by crashed crawls) runs as part of the full crawl, at
most about once a day. Without an indexed Job, `php /app/bin/console app:crawl`
with no `--site` crawls every site in one pod.

Commands for manual use, in a worker pod:

- `php /app/bin/console app:queue`: the queue and its failed changes.
- `php /app/bin/console app:queue --retry-failed`: queues the failed changes
  again.

## Technologies

| Technology | Used for |
|---|---|
| [PHP](https://www.php.net) 8.5 and [Symfony](https://symfony.com) 7.4 | The application: the webhook's HTTP API and the console commands (`app:worker`, `app:crawl`, `app:setup`). |
| [FrankenPHP](https://frankenphp.dev) | The webhook's web server, in the webhook image. Listens on port 8080. |
| [Elastic Open Crawler](https://github.com/elastic/crawler) (JRuby) | Fetches the pages, in the worker image. Run by the worker and the full crawl as a child process. |
| [Redis](https://redis.io), with [Sentinel](https://redis.io/docs/latest/operate/oss_and_stack/management/sentinel/) for high availability | The queue between the webhook and the workers. The only state the components share. |
| [Elasticsearch](https://www.elastic.co/elasticsearch) | The search index, the embedding cache, and each crawl's temporary index. External to the project. |
| [OpenAI](https://platform.openai.com) or Azure OpenAI embeddings API | Vectors for the page content (`text-embedding-3-large`). External. |
| Docker images on [City-of-Helsinki/drupal-docker-images](https://github.com/City-of-Helsinki/drupal-docker-images) (`helfi-search/`) | The base images: `helfi-search-webhook` and `helfi-search-elasticsearch-crawler`, published on GitHub Container Registry. This repository's `docker/openshift/` Dockerfiles add the application code on top. |

## OpenShift resources

- **Deployments**: the webhook (two or more replicas) and the worker (two
  replicas). Every component can run as several replicas: they coordinate
  through Redis.
- **CronJob**: the nightly full crawl.
- **Job or init container**: the index setup.
- **Service and Route**: for the webhook only. The worker and the crawl
  receive no traffic.
- **Secrets**: the webhook token, the Elasticsearch credentials, the OpenAI
  API key, and the Redis password.
- **ConfigMap or environment variables**: the Elasticsearch and Redis
  addresses, and the OpenAI endpoint. The sites to crawl
  (`config/crawler.yml`) are built into the images.
- **Redis**: the platform's Sentinel setup, or one Redis server. The queue is
  small, and if it is lost, the next full crawl catches up.

No persistent volumes are needed: every component keeps its state in Redis
or Elasticsearch.

## Platform requirements

- **Security**: both images run as an arbitrary non-root user in group 0, so
  they work under OpenShift's default `restricted` security context
  constraint.
- **Network access**: the webhook needs Redis. The worker and the full crawl
  need Redis, Elasticsearch, the OpenAI API, and the crawled hel.fi sites
  over HTTPS.
- **Inbound traffic**: the hel.fi sites (Drupal) call the webhook's Route,
  authenticated with a shared bearer token.
- **Resources**: the crawler runs on the JVM, so the worker and the full
  crawl pods need noticeably more memory than the webhook. Size a worker for
  one crawl at a time.
- **Elasticsearch storage**: the vectors take space, about 12 kB per chunk in
  the search index and 16 kB in the embedding cache.

## Build and release

The images are built from `docker/openshift/webhook/Dockerfile` and
`docker/openshift/worker/Dockerfile`. The `DOCKER_BUILD_TAG` build argument
selects the base image tag: `dev` in the testing and staging environments,
`latest` in production. Symfony's cache is built into the image, and
the images run with `APP_ENV=prod`.

## Operations

- **Logs**: every component writes to stderr, so the logs are in the
  container logs.
- **Health**: the webhook's `GET /health` checks Redis and the configuration;
  `GET /status` shows the queue and the active workers. The worker's liveness
  probe checks that it is still making progress.
- **Shutdown**: on SIGTERM, a worker stops its crawl and returns its changes
  to the queue, so rolling deployments lose nothing.
- **Failed changes**: `bin/console app:queue` in a worker pod lists them, and
  `--retry-failed` queues them again.
