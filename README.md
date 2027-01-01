# Laravel Deploy Watch

Know which version every Laravel queue worker is **really** running after a deploy.

A queue worker keeps the code it booted with. If a restart signal is lost, a container comes back
with an old image or a job takes too long, the deploy looks fine while old code keeps processing
jobs. This package records each deployment, lets each worker report the version it loaded, and
gives you one command that fails when they do not match and tells you why.

## Requirements

- PHP 8.3+
- Laravel 12.18 or later, or Laravel 13 (Laravel 12 supports PHP up to 8.5)
- MySQL, PostgreSQL or SQLite, shared by your servers
- Workers started with `queue:work` or Laravel Horizon

## Installation

```bash
composer require paeire/laravel-deploy-watch
php artisan migrate
```

Workers report on their own from their next start. Optionally publish the config:

```bash
php artisan vendor:publish --tag=deploy-watch-config
```

## Usage

Add three commands to the deployment of each server:

```bash
php artisan deploy-watch:start "$VERSION"

php artisan migrate --force
php artisan queue:restart

php artisan deploy-watch:finish
php artisan deploy-watch:check "$VERSION" --wait=60 --expect=2
```

Pass the version to `deploy-watch:check` too. It then fails when that deployment was not recorded,
for example because the database was not available, instead of comparing the workers with the
previous one. Without the version, a deployment that is still in progress is only a warning. Pass
the exact number of workers to `--expect`: it is the only way to notice a worker that never reports,
such as one that starts from an image without this package.

The version is checked against the deployments of the current server. From any other machine, name the
servers with `--server`.

Restart the workers with `queue:restart` or `horizon:terminate` as usual. The package notices either
command and uses that moment to tell a worker that never restarted from one that restarted with old
code. Without one of those commands, the end of the deployment is used.

`deploy-watch:start` and `deploy-watch:finish` never break a deployment: if the database is not
available they print a warning and exit with `0`. `deploy-watch:start` only fails when there is no
version to record or an option is not valid.

### Recording a deployment

| Command | Option | Description |
| --- | --- | --- |
| `deploy-watch:start {version?}` | `--server=` | Server that receives the deployment. |
| | `--no-restart` | The change does not affect the queue workers. |
| | `--rollback` | The deployment goes back to an earlier version. |
| | `--url=` | Link to the deployment, with `http` or `https`. |
| `deploy-watch:finish` | `--server=` | Server that received the deployment. |
| | `--failed` | The deployment failed. |
| | `--step=` | Step that failed. Implies `--failed`. |

If you omit the version, `deploy-watch:start` takes it from the current code. Run it after the new
code is in place, or it records the old version.

Several servers that start the same version share one deployment, at the same time or one after
another within 15 minutes. Each server keeps its own result.

### Checking the workers

| Option | Description |
| --- | --- |
| `{version?}` | Fail when the latest deployment of this server is not that version, failed or did not restart the workers. |
| `--wait=60` | Wait up to that many seconds for every worker to be current. |
| `--expect=2` | Minimum number of workers. Use `--expect=emails:2` for one queue. Repeatable. |
| `--server=web-1` | Only check that server. Repeatable. |
| `--strict` | Fail on warnings too. |
| `--json` | Print the report as JSON. |

The command exits with `0` when everything is fine, `1` when there is an error and `2` when an
option is not valid. It only reads, so you can also run it on a schedule. At least one worker is expected by default. Use `--expect=0` when there may be
none.

| State | Meaning | Result |
| --- | --- | --- |
| `current` | It runs the deployed version. | Passes |
| `finishing` | It runs an earlier version because it is still finishing a job. | Warning |
| `outdated` | It has not restarted. The message says whether it saw the restart signal. | Error |
| `old image` | It restarted, but with an old image or release directory. | Error |
| `silent` | It stopped reporting without stopping cleanly. | Error |
| `unknown` | Its version could not be resolved, or there is no deployment to compare with. | Error |

A failed deployment is a warning, and an error when you pass its version. A worker that died without
stopping cleanly is not listed once a newer worker of the same server and queue has started, because
that is how a process manager replaces it. Use `--expect` to notice that one is missing.

A busy worker does not report until its job ends. If it dies in the middle of a job, it is `silent`
once the time limit of that job is over. Without a time limit, or without the `pcntl` extension,
`DEPLOY_WATCH_BUSY_TOLERANCE` applies. A worker that Laravel stops because a job reached its time
limit stays in the report for about a minute, until its replacement takes its place.

## Checking the waiting jobs before you deploy

A job that is already in the queue was stored by the old code. If you rename its class, add an
argument to its constructor or remove an enum case, it fails as soon as a new worker picks it up.
Run this command **with the new code, before you restart the workers**:

```bash
php artisan deploy-watch:queue
```

It exits with `1` when a waiting, delayed or reserved job could not be loaded, so your deployment can
stop there. With releases, run it in the new directory before you switch to it. With Docker, run it
in the new image, connected to the same queue:

```bash
docker run --rm --env-file .env your-app:new php artisan deploy-watch:queue
```

| Finding | Result |
| --- | --- |
| A class, listener, model, enum case or method that a job needs no longer exists | Error |
| A constructor argument that the job was stored without, even an optional one | Error |
| A property whose new type or visibility does not accept the stored value | Error |
| A job that cannot be read or decrypted | Error |
| A property that was removed, so its stored value is lost | Warning |
| A closure, a job that is too large, or a queue that could not be checked completely | Warning |

| Option | Description |
| --- | --- |
| `--connection=redis` | Only check that queue connection. Repeatable. |
| `--queue=emails` | Only check that queue. Repeatable. |
| `--ignore='App\Old\*'` | Skip those classes. Repeatable. Use `ignored_jobs` in the config to always skip them. |
| `--limit=10000` | Maximum number of jobs to check in each queue. It starts with the oldest ones. |
| `--strict` | Fail on warnings too. |
| `--json` | Print the report as JSON. |

By default it checks every queue of the default connection and of those that your workers reported. It
also checks the other connections in `config/queue.php` that it can read, and it lists the ones that
it cannot. The table shows every queue that was checked. The queues of a Redis cluster cannot be
listed, so name them with `--queue`.

A connection that your application does not use can slow the command down if its server does not
answer. Use `--connection` to check only the ones that you use.

A warning does not stop your deployment. Add `--strict` if you also want to stop when something could
not be checked or when a value would be lost.

To fix a finding, wait until those jobs finish, give the new property a default value outside the
constructor, or keep the old class name with `class_alias` until the queue is empty.

The command reads the stored data without building, changing or running any job, and it never prints
the values inside. It loads the classes that the jobs name through your autoloader. Know its limits:

- It compares the shape of each job with your code. It cannot know if the job will succeed.
- Laravel does not store a property that has its default value when the job uses `SerializesModels`. If
  you change that default, the jobs that are waiting take the new one, and the command cannot tell.
- It does not compare the properties of classes that restore themselves with `__unserialize`, such as
  Carbon.
- Jobs that the old code adds after the check are not covered. Restart the workers soon after it.
- SQS and Beanstalkd do not let their jobs be listed, so it warns that they were not checked. Use
  `--strict` to fail in that case.

## How the version is resolved

The first value found is used:

1. `DEPLOY_WATCH_VERSION`
2. The file in `DEPLOY_WATCH_VERSION_FILE`, or `REVISION` in the application directory
3. The commit in `.git`
4. The name of the directory, when the application lives in `releases/<name>`

Each worker resolves its version once, when it starts. Pass to `deploy-watch:start` the same value
that the workers resolve: a full commit is not the same as a short one. Only the first line of a file
is used, without control characters. For anything else, set `version_resolver` to a class that implements
`Paeire\LaravelDeployWatch\Contracts\ResolvesVersion`.

### Docker

Store the version in the image, so that it always matches the code:

```dockerfile
ARG VERSION
RUN echo "$VERSION" > REVISION
```

A container gets a new hostname each time it is created, so give each server a stable name with
`DEPLOY_WATCH_SERVER`, in the workers and in the container that runs the deployment commands.

If you run `config:cache` while building the image, `DEPLOY_WATCH_SERVER` is read at that moment and
not when the container starts. Cache the configuration on start, or pass `--server` to the
deployment commands and leave the workers of every server compared with the latest deployment.

## Configuration

| Variable | Default | Description |
| --- | --- | --- |
| `DEPLOY_WATCH_ENABLED` | `true` | Let the workers report. |
| `DEPLOY_WATCH_APP` | `APP_NAME` | Name of the application, when several share a database. |
| `DEPLOY_WATCH_SERVER` | _(hostname)_ | Name of the server. |
| `DEPLOY_WATCH_CONNECTION` | _(default connection)_ | Database connection for the package tables. |
| `DEPLOY_WATCH_VERSION` | | Version of the code. |
| `DEPLOY_WATCH_VERSION_FILE` | `REVISION` | File that holds the version. |
| `DEPLOY_WATCH_HEARTBEAT` | `15` | Seconds between reports of an idle worker. |
| `DEPLOY_WATCH_WRITE_TIMEOUT` | `2` | Seconds a worker waits for a locked table before it skips a report. `0` keeps the limits of the connection. |
| `DEPLOY_WATCH_SILENT_AFTER` | `60` | Seconds without a report before an idle worker is silent. |
| `DEPLOY_WATCH_GRACE` | `300` | Seconds a worker may take to finish its job after a restart. |
| `DEPLOY_WATCH_BUSY_TOLERANCE` | `3600` | Seconds a job without a time limit may run before its worker is silent. |
| `DEPLOY_WATCH_DEPLOYMENT_TIMEOUT` | `3600` | Seconds before an unfinished deployment is reported. |
| `DEPLOY_WATCH_JOIN_WINDOW` | `900` | Seconds another server has to join a finished deployment. |
| `DEPLOY_WATCH_FORGET_AFTER` | `604800` | Seconds before a silent worker is deleted. |

Set a different tolerance for a queue with long jobs in `busy_tolerance_seconds.queues`.

## What happens when the database fails

A report that cannot be stored is ignored, and the worker waits longer before each new attempt, up to
5 minutes. Nothing is written while the time limit of a job is running, so a slow database does not
make a job fail.

A worker waits at most `DEPLOY_WATCH_WRITE_TIMEOUT` seconds for a locked table. That limit does not
cover a server that stops answering: the worker then waits as long as its connection allows, with a
job already reserved. If that takes longer than the `retry_after` of the queue, another worker may
run the same job too. To avoid it, set `DEPLOY_WATCH_CONNECTION` to a connection of its own with short
timeouts.

Errors are printed without the query. Add `-v` to see the details.

## Deleting old deployments

```bash
php artisan deploy-watch:prune --days=365
```

The deployments that the workers are compared with are always kept.

## Custom checks

Add a class that implements `Paeire\LaravelDeployWatch\Contracts\Check` to the `checks` list. It
receives a `Snapshot` and returns `Finding` objects, which appear in the command and in the JSON.

## Testing

```bash
composer test
```

## License

MIT. See [LICENSE](LICENSE).
