<?php

namespace Tests\Concerns;

trait ConfiguresDeploymentReadiness
{
    private function configureValidProduction(): void
    {
        config()->set('app.env', 'production');
        config()->set('app.debug', false);
        config()->set('app.key', 'base64:'.base64_encode('0123456789abcdef0123456789abcdef'));
        config()->set('app.url', 'https://api.galotxesmonover.es');
        config()->set('app.frontend_url', 'https://galotxesmonover.es');
        config()->set('database.default', 'mariadb');
        config()->set('database.connections.mariadb.driver', 'mariadb');
        config()->set('database.connections.mariadb.password', 'database-secret');
        config()->set('cors.allowed_origins', ['https://galotxesmonover.es']);
        config()->set('cors.allowed_origins_patterns', []);
        config()->set('cors.supports_credentials', false);
        config()->set('session.driver', 'database');
        config()->set('session.secure', true);
        config()->set('session.http_only', true);
        config()->set('session.same_site', 'lax');
        config()->set('cache.default', 'database');
        config()->set('queue.default', 'sync');
        config()->set('logging.default', 'stderr');
        config()->set('deployment.trusted_proxies', '*');
        config()->set('filesystems.default', 'local');
        config()->set('contact.form_enabled', false);
        config()->set('contact.notification.enabled', false);
        config()->set('school.enrollment_enabled', false);
        config()->set('public_identity.authorization_enabled', false);
        config()->set('public_identity.notification_enabled', false);
        config()->set('deployment.scheduler_enabled', false);
        config()->set('mail.default', 'resend');
        config()->set('services.resend.key', 're_test_deployment_secret');
        config()->set('mail.from.address', 'notificaciones@galotxesmonover.es');
        config()->set('mail.from.name', 'Club Galotxes Monòver');
    }

    private function configureValidStaging(): void
    {
        $this->configureValidProduction();

        config()->set('app.env', 'staging');
        config()->set('app.url', 'https://api-staging.galotxesmonover.es');
        config()->set('app.frontend_url', 'https://staging.galotxesmonover.es');
        config()->set('cors.allowed_origins', ['https://staging.galotxesmonover.es']);
        config()->set('mail.default', 'array');
        config()->set('services.resend.key', '');
        config()->set('mail.from.address', 'no-reply@staging.invalid');
        config()->set('mail.from.name', 'Club Galotxes Monòver (staging)');
    }
}
