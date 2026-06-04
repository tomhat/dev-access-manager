# dev-access-manager: local Apache verification image (Issue #4, optional)
#
# php:8.3-apache bundles Apache + mod_php in a single image, matching the
# simple, shared-hosting-like deployment this project targets. The PHP version
# satisfies composer's "php: >=8.1" requirement.
FROM php:8.3-apache

# Replace the default site with our vhost: DocumentRoot=public and
# AllowOverride All so that the .htaccess under test is actually evaluated.
COPY docker/apache/dev-access-manager.conf /etc/apache2/sites-available/000-default.conf

# mod_rewrite is commonly relied on by .htaccess files; enable it so generated
# or hand-written rules behave as on a typical Apache host.
RUN a2enmod rewrite
