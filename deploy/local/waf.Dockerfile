# ModSecurity/OWASP CRS firewall with Debian's security updates applied to the
# packages Trivy reported as fixable (4 December 2026: OpenSSL, Kerberos, zstd).
FROM owasp/modsecurity-crs:4.30.0-nginx-202611190211
USER root
RUN apt-get update     && apt-get install -y --no-install-recommends --only-upgrade         libssl3t64 openssl openssl-provider-legacy libzstd1         libgssapi-krb5-2 libk5crypto3 libkrb5-3 libkrb5support0     && rm -rf /var/lib/apt/lists/*
USER nginx
