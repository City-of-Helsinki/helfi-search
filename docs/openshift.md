# Running on OpenShift

How to set the service up in an OpenShift project. For how it works, see the
[README](../README.md), and for several replicas at once,
[Running several replicas](../README.md#running-several-replicas).

![A hel.fi site sends POST /webhook to the webhook, which adds the change to the Redis queue; workers apply the queued changes to Elasticsearch, and the full crawl indexes into Elasticsearch too.](architecture.svg)

## Components

One PHP application, built into two images: `webhook` and `worker`.

| Component | Runs as | Image | Command |
|---|---|---|---|
| Webhook: queues change notifications, stores search queries | Deployment (2 or more replicas), Service and Route | webhook | Image default (FrankenPHP on port 8080) |
| Worker: reindexes the queued changes | Deployment (2 replicas) | worker | Image default (`php /app/bin/console app:worker`) |
| Setup: creates missing indexes | Job, on every deployment, before the rest | worker | `php /app/bin/console app:setup` |
| Full crawl: crawls every site, removes deleted pages, daily clean-up | Nightly CronJob | worker | `php /app/bin/console app:crawl --site=$(JOB_COMPLETION_INDEX)` |

The images run as any non-root user, under the default `restricted-v2` SCC. No
persistent volumes are needed, but the root filesystem must be writable (don't
set `readOnlyRootFilesystem`).

### Elasticsearch access

Two API keys, so the public webhook can only touch the search queries:

```
POST /_security/api_key
{
  "name": "helfi-search-worker",
  "role_descriptors": {
    "worker": {
      "cluster": ["monitor"],
      "indices": [{ "names": ["hel-fi*"], "privileges": ["read", "write", "manage"] }]
    }
  }
}

POST /_security/api_key
{
  "name": "helfi-search-webhook",
  "role_descriptors": {
    "webhook": {
      "indices": [{ "names": ["hel-fi-search-queries"], "privileges": ["read", "write"] }]
    }
  }
}
```

Use the `encoded` value of each response as `ELASTICSEARCH_API_KEY`. Setup, the
worker and the full crawl use the worker key. Without the `monitor` cluster
privilege they fail with "Elasticsearch was not ready within 60s".

A username and password work too: `ELASTICSEARCH_USERNAME` and
`ELASTICSEARCH_PASSWORD`.

## Setting up

The manifests below are a starting point. 

### 1. Build the images

Build from the repository root:

| Image | Dockerfile |
|---|---|
| webhook | `docker/openshift/webhook/Dockerfile` |
| worker | `docker/openshift/worker/Dockerfile` |

The build argument `DOCKER_BUILD_TAG` selects the tag of the base images (from
[City-of-Helsinki/drupal-docker-images](https://github.com/City-of-Helsinki/drupal-docker-images),
`helfi-search/`): `dev` in testing and staging, `latest` (the default) in
production.

The worker's BuildConfig; the webhook's differs only in its name, Dockerfile
and output:

```yaml
apiVersion: build.openshift.io/v1
kind: BuildConfig
metadata:
  name: helfi-search-worker
spec:
  source:
    type: Git
    git:
      uri: https://github.com/City-of-Helsinki/helfi-search
      ref: main
  strategy:
    type: Docker
    dockerStrategy:
      dockerfilePath: docker/openshift/worker/Dockerfile
      buildArgs:
        - name: DOCKER_BUILD_TAG
          value: latest
  output:
    to:
      kind: DockerImage
      name: <registry>/helfi-search-worker:<tag>
    pushSecret:
      name: <registry secret>
```

`config/crawler.yml` is built into the images, so changing it needs a new build
of both.

### 2. Create the configuration and the secrets

The README describes every variable: [Configuration](../README.md#configuration).
All pods need `APP_ENV=prod`, which the images already set.

```yaml
# helfi-search
# With the scheme, without a path. The port is always added to it, and is
# 9200 unless set here.
ELASTICSEARCH_HOST: https://<elasticsearch host>
ELASTICSEARCH_PORT: "9200"
# Sentinel. For a single server, set only REDIS_URL: redis://<host>:6379
REDIS_SENTINELS: tcp://<sentinel-0>:26379,tcp://<sentinel-1>:26379
REDIS_SENTINEL_SERVICE: <the master's name in Sentinel>
# For Azure: https://<resource>.openai.azure.com/openai/deployments/{model}
OPENAI_BASE_URL: https://api.openai.com/v1

# helfi-search-webhook
WEBHOOK_TOKEN: <a long random string, e.g. from openssl rand -hex 32>
ELASTICSEARCH_API_KEY: <the webhook key>
REDIS_PASSWORD: <if Redis has one>

# helfi-search-worker
ELASTICSEARCH_API_KEY: <the worker key>
OPENAI_API_KEY: <the embeddings API key>
REDIS_PASSWORD: <if Redis has one>
```

If the sentinels have a password of their own, add `REDIS_SENTINEL_PASSWORD`.

### 3. Create the indexes

Run this on every deployment, and wait for it to finish before starting the
new pods. It creates the missing indexes and leaves existing ones alone. If a
worker or crawl writes first, Elasticsearch may create `hel-fi` itself, with
the wrong mapping.

```yaml
apiVersion: batch/v1
kind: Job
metadata:
  generateName: helfi-search-setup-   # needs "oc create", not "oc apply"
spec:
  backoffLimit: 3
  ttlSecondsAfterFinished: 86400
  template:
    spec:
      restartPolicy: Never
      containers:
        - name: setup
          image: <registry>/helfi-search-worker:<tag>
          args: ["php", "/app/bin/console", "app:setup"]
          envFrom:
            - configMapRef:
                name: helfi-search
            - secretRef:
                name: helfi-search-worker
```

### 4. Deploy the webhook

```yaml
apiVersion: apps/v1
kind: Deployment
metadata:
  name: helfi-search-webhook
spec:
  replicas: 2
  selector:
    matchLabels:
      app: helfi-search-webhook
  template:
    metadata:
      labels:
        app: helfi-search-webhook
    spec:
      containers:
        - name: webhook
          image: <registry>/helfi-search-webhook:<tag>
          ports:
            - containerPort: 8080
          envFrom:
            - configMapRef:
                name: helfi-search
            - secretRef:
                name: helfi-search-webhook
          # 503 when Redis is down, so it's not the liveness probe: a restart
          # wouldn't help.
          readinessProbe:
            httpGet:
              path: /health
              port: 8080
            timeoutSeconds: 5
          livenessProbe:
            tcpSocket:
              port: 8080
          resources:
            requests:
              cpu: 100m
              memory: 128Mi
            limits:
              memory: 512Mi
---
apiVersion: v1
kind: Service
metadata:
  name: helfi-search-webhook
spec:
  selector:
    app: helfi-search-webhook
  ports:
    - name: http
      port: 8080
      targetPort: 8080
---
apiVersion: route.openshift.io/v1
kind: Route
metadata:
  name: helfi-search-webhook
spec:
  host: <webhook hostname>
  to:
    kind: Service
    name: helfi-search-webhook
  port:
    targetPort: http
  tls:
    termination: edge
    insecureEdgeTerminationPolicy: Redirect
```

### 5. Deploy the worker

```yaml
apiVersion: apps/v1
kind: Deployment
metadata:
  name: helfi-search-worker
spec:
  replicas: 2
  selector:
    matchLabels:
      app: helfi-search-worker
  template:
    metadata:
      labels:
        app: helfi-search-worker
    spec:
      # On SIGTERM the worker stops its crawl and returns the batch to the queue.
      terminationGracePeriodSeconds: 30
      containers:
        - name: worker
          image: <registry>/helfi-search-worker:<tag>
          envFrom:
            - configMapRef:
                name: helfi-search
            - secretRef:
                name: helfi-search-worker
          # The worker touches the file while it works or waits.
          livenessProbe:
            exec:
              command: ["sh", "-c", "find /tmp/worker-alive -mmin -15 | grep -q ."]
            initialDelaySeconds: 30
            periodSeconds: 30
          resources:
            requests:
              cpu: 250m
              memory: 1Gi
            limits:
              memory: 2Gi
```

The worker has no port, so it needs no Service and no readiness probe.

### 6. Schedule the full crawl

An indexed Job with one pod per site. Kubernetes sets `JOB_COMPLETION_INDEX` in
each pod (0, 1, 2, …), and `--site=<n>` crawls the nth site in
`config/crawler.yml`, counting from 0.

```yaml
apiVersion: batch/v1
kind: CronJob
metadata:
  name: helfi-search-crawl
spec:
  schedule: "0 1 * * *"
  timeZone: Europe/Helsinki
  concurrencyPolicy: Forbid
  jobTemplate:
    spec:
      completionMode: Indexed
      completions: 2        # the number of sites in crawler.yml
      parallelism: 2        # how many sites to crawl at once
      backoffLimit: 2
      template:
        spec:
          restartPolicy: Never
          containers:
            - name: crawl
              image: <registry>/helfi-search-worker:<tag>
              # Kubernetes expands $(...). Inside "sh -c", use
              # ${JOB_COMPLETION_INDEX} instead.
              args: ["php", "/app/bin/console", "app:crawl", "--site=$(JOB_COMPLETION_INDEX)"]
              envFrom:
                - configMapRef:
                    name: helfi-search
                - secretRef:
                    name: helfi-search-worker
              resources:
                requests:
                  cpu: 500m
                  memory: 1Gi
                limits:
                  memory: 2Gi
```

Keep `completions` equal to the number of sites in `crawler.yml`: with fewer,
the last sites are never crawled, and with more, the extra pods fail. Without an
indexed Job, `app:crawl` with no `--site` crawls every site in one pod.

A full crawl removes the pages it didn't find. If it finds no pages at all on a
site, e.g. because the site is down, it keeps the site's indexed pages and the
Job fails. A site that goes down partway through its crawl can still lose the
pages that weren't reached, until the next full crawl. So don't schedule the
crawl during the sites' maintenance windows.

### 7. Index the sites and check that it works

Run the first full crawl without waiting for the night:

```bash
oc create job --from=cronjob/helfi-search-crawl helfi-search-crawl-first
oc logs -f -l job-name=helfi-search-crawl-first --prefix
```

Each site's log has a line `Processed <n> page(s)`. If a pod fails with "No pages
found on …", it can't reach the site.

Then check the webhook:

```bash
URL=https://<webhook hostname>
TOKEN=<WEBHOOK_TOKEN>

# {"status":"ok"}
curl "$URL/health"
# Lists both workers
curl -H "Authorization: Bearer $TOKEN" "$URL/status"
# 202; after about a minute, the worker logs "Batch ... done."
curl -H "Authorization: Bearer $TOKEN" "$URL/webhook" \
  -d '{"url": "https://nuorten.hel.fi/", "action": "update"}'
```

Finally, configure the sites to send their changes to `$URL/webhook` with the
token: see [Webhook API](../README.md#webhook-api).

## Memory

The worker and the full crawl run the crawler on the JVM, which uses at most a
quarter of the container's memory limit as its heap: 512 MB of 2 GiB. So a
memory limit must be set, and raising it also raises the heap. To give the
crawler a larger share, set `JAVA_TOOL_OPTIONS=-XX:MaxRAMPercentage=50`.

The values above are estimates to adjust from the pods' real use. In a local
test, a crawl of 200 URLs used about 700 MiB, a worker updating one page 500 MiB,
and the webhook 110 MiB. A full crawl of a large site uses more.

## Operations

- **Deploying a new version**: build both images, run the setup Job, then update
  the Deployments and the CronJob.
- **Adding a site**: add it to `domains` in `config/crawler.yml`, increase
  `completions`, deploy, and run a full crawl.
- **Logs**: stdout and stderr of the pods.
- **Queue**: `GET /status` on the webhook, or in a worker pod:
  `oc exec deploy/helfi-search-worker -- php /app/bin/console app:queue`. It also
  lists the failed changes; `--retry-failed` queues them again.
- **Worth an alert**: failed crawl Jobs, a growing `pending` or `failed` count in
  `GET /status`, and an empty `workers` list.
