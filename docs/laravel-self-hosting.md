# Self-hosting Plane

For a local installation, install Composer and npm dependencies, build the frontend, then start the application with `php artisan serve`. The local launcher initializes SQLite and starts the queue worker, scheduler and collaboration listener. [Installation and storage](rewrite-inventory/local.md)

For a server installation, use the native deployment guide for the release image, configuration, persistent storage and backup procedures. [Deployment guide](../deployments/laravel/README.md)
