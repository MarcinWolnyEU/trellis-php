# php:8.3-cli-alpine with bash (the oracle's driver is bash; the shell under test is /bin/sh, which is busybox ash) and GNU coreutils (split -n)
FROM php:8.3-cli-alpine
RUN apk add --no-cache bash coreutils
