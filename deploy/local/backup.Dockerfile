# PostgreSQL client tools plus GnuPG, for encrypted backups of the database and
# the uploaded files.
FROM postgres:17.12-alpine3.24
# gosu only drops root for the database server, which this image never runs; it
# carries the Go advisories Trivy reports for the PostgreSQL image.
RUN apk upgrade --no-cache && apk add --no-cache gnupg && rm -f /usr/local/bin/gosu
COPY backup.sh /usr/local/bin/margin-backup
RUN sed -i 's/\r$//' /usr/local/bin/margin-backup && chmod 755 /usr/local/bin/margin-backup
# Not root. 33 is the application's www-data, which owns the uploaded files.
# (backup.ps1 -Restore runs as root, because it replaces those files.)
ENV GNUPGHOME=/tmp/gnupg HOME=/tmp
RUN install -d -m 700 -o 33 -g 33 /tmp/gnupg
USER 33:33
ENTRYPOINT ["margin-backup"]
CMD ["loop"]
