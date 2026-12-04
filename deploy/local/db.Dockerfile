# PostgreSQL with Alpine's security updates applied at build time (Trivy,
# 4 December 2026: the stock tag carried fixable OpenSSL, libxml2 and BusyBox
# advisories).
FROM postgres:17.12-alpine3.24
RUN apk upgrade --no-cache
