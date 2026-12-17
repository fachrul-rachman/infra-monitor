# Infra Monitor Laravel

Send a heartbeat from a Laravel 13 application to its registered application in Infra Monitor. The first release reports scheduler activity once a minute when enabled.

## Install

Use Laravel 13, a supported PHP version compatible with Laravel 13, the PHP cURL extension, a CA trust store, synchronized time and the application's Laravel scheduler.

Add the package's public Git repository to the monitored project's Composer repositories. Replace the example URL with the published repository URL.

```
composer config repositories.infra-monitor vcs https://github.com/OWNER/laravel-monitor
composer require infra-monitor/laravel-monitor:^0.1
```

Register the application in Infra Monitor and use its ID from the application detail URL. Issue the token in a private Infra Monitor terminal.

```
php artisan monitor:application-token APPLICATION_ID
```

Place the one-time token into the monitored application's private environment. Set the HTTPS origin to the Infra Monitor instance on port 443, without a path.

```
INFRA_MONITOR_REPORTING_ENABLED=true
INFRA_MONITOR_INTERNAL_CHECKS_ENABLED=false
INFRA_MONITOR_ORIGIN=https://monitor.example.com
INFRA_MONITOR_APPLICATION_TOKEN=
```

Refresh Laravel's config cache when it is used. Protect the cached configuration as a secret-bearing file. Run <code>php artisan infra-monitor:heartbeat</code> once and check the **Laravel heartbeat** section in Infra Monitor. Confirm the recurring entry with <code>php artisan schedule:list</code>. If several instances serve the application, designate one scheduler to send its heartbeat.

## Data and delivery

The heartbeat contains a schema version, a random report ID, an observation time and the installed package version. Infra Monitor resolves the application from the credential. The scheduled commands run in the background and verify TLS. They retry certain transient delivery failures once with the same report ID. Each HTTPS attempt has a three-second timeout. A failed delivery is visible as a gap in the application detail.

### Database and local storage

Update Infra Monitor before enabling internal reports. Set <code>INFRA_MONITOR_INTERNAL_CHECKS_ENABLED=true</code> to collect both results every five minutes and use <code>php artisan infra-monitor:heartbeat --internal</code> to verify them immediately. Refresh cached configuration after changing the setting.

- The database probe uses the application's default read connection with PostgreSQL, MySQL or MariaDB. It runs <code>SELECT 1</code>. Other drivers report <code>unsupported</code>.
- The storage probe checks whether the configured Laravel <code>local</code> disk's root directory is readable. It checks the directory itself without opening, listing or writing files.
- Each probe runs in its own process with a three-second limit. The report adds only the two outcomes, with no connection details, paths or exception contents. Schedule delivery through one designated application instance. The package's scheduling does not require access to a database cache to run these checks.

## Rotate, update and remove

Reissue the token from Infra Monitor to immediately invalidate the previous one. Replace it in the application's private environment and refresh cached configuration before verifying a heartbeat.

Update to a reviewed version tag through Composer. Verify the schedule and check the first report after upgrading. Test packages from a local copy using Composer's path repository with explicit version metadata, or a local Git repository with release tags. Release tags use stable semantic versions.

For removal, revoke the credential in Infra Monitor with <code>php artisan monitor:application-token APPLICATION_ID --revoke</code>, disable reporting, remove <code>infra-monitor/laravel-monitor</code> through Composer, remove its private environment values and refresh cached configuration. Infra Monitor retains historical reports for the configured retention window.
