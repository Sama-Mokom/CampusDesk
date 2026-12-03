FROM node:26-alpine@sha256:0b8e30cad39525bc7475b098af04fae90f37a981945a51bc129288087ec9129f AS build

WORKDIR /app

COPY package.json package-lock.json ./

RUN npm ci

COPY . .

ARG VITE_API_URL=/api
ARG VITE_APP_BUILD_SHA=unknown
ENV VITE_API_URL=${VITE_API_URL}
ENV VITE_APP_BUILD_SHA=${VITE_APP_BUILD_SHA}

RUN npm run build

FROM nginx:alpine@sha256:7fc0fb4af7bf006aeb31aea88069976060f8f0a0a86b667126742cc17f4e31ae

ARG APP_BUILD_SHA=unknown
ENV APP_BUILD_SHA=${APP_BUILD_SHA}

# Pin the Alpine revisions that carry the fixes the scan reports, because the
# digest-pinned nginx base predates them and no newer base exists yet:
#   libxml2 2.13.9-r4/r5  (CVE-2026-11979 and five others)
#   busybox, busybox-binsh, ssl_client 1.37.0-r32  (CVE-2026-140044)
#   libcrypto3, libssl3 3.5.10-r0  (CVE-2026-107494, CVE-2026-124709)
# Adding the same package at a newer revision upgrades it in this layer. The
# pins fail loudly if Alpine prunes a revision, and they are removed once
# nginx:alpine republishes against the fixed packages.
RUN apk add --no-cache jq \
    "libxml2=2.13.9-r5" \
    "busybox=1.37.0-r32" \
    "busybox-binsh=1.37.0-r32" \
    "ssl_client=1.37.0-r32" \
    "libcrypto3=3.5.10-r0" \
    "libssl3=3.5.10-r0"

COPY --from=build /app/dist /usr/share/nginx/html

COPY docker/nginx.conf /etc/nginx/conf.d/default.conf

COPY --chmod=0755 docker/40-generate-config.sh /docker-entrypoint.d/40-generate-config.sh

EXPOSE 80
