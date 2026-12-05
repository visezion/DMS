# syntax=docker/dockerfile:1
# DMS Authentication Service image (Windows sign-in bridge). Build context: identity/auth-service
# (deploy/docker/docker-compose.prod.yml does this under the compose profile "identity").
#   docker build -f identity/auth-service/deploy/Dockerfile identity/auth-service

# Stage 1: restore (cached on the project files) and publish.
FROM mcr.microsoft.com/dotnet/sdk:8.0 AS build
WORKDIR /src
COPY nuget.config ./
COPY src/Dms.Identity.AuthService/Dms.Identity.AuthService.csproj src/Dms.Identity.AuthService/
COPY src/Dms.Identity.AuthService.Core/Dms.Identity.AuthService.Core.csproj src/Dms.Identity.AuthService.Core/
RUN dotnet restore src/Dms.Identity.AuthService/Dms.Identity.AuthService.csproj
COPY src/Dms.Identity.AuthService/ src/Dms.Identity.AuthService/
COPY src/Dms.Identity.AuthService.Core/ src/Dms.Identity.AuthService.Core/
RUN dotnet publish src/Dms.Identity.AuthService/Dms.Identity.AuthService.csproj \
    -c Release -o /out --no-restore -p:UseAppHost=false

# Stage 2: runtime, non-root. uid/gid 82 is the user of the DMS app container (php-fpm), which owns the token file
# (storage/app/identity/service.token, mode 0600) and the TLS key; the service must be the same user to read them.
FROM mcr.microsoft.com/dotnet/aspnet:8.0 AS runtime
RUN apt-get update \
    && apt-get install -y --no-install-recommends libldap-2.5-0 ca-certificates \
    && rm -rf /var/lib/apt/lists/* \
    && groupadd --gid 82 dms \
    && useradd --uid 82 --gid 82 --no-create-home --shell /usr/sbin/nologin dms
WORKDIR /app
COPY --from=build /out/ ./

# Only where to listen and how to reach the backend are set here; directory settings and secrets come from the DMS backend.
# compose overrides the paths. The backend URL must be loopback (the service refuses anything else).
ENV DOTNET_ENVIRONMENT=Production \
    ASPNETCORE_ENVIRONMENT=Production \
    DOTNET_EnableDiagnostics=0 \
    AuthService__Server__Listen=https://0.0.0.0:9443 \
    AuthService__Server__TlsCertificatePath=/etc/dms/tls/fullchain.pem \
    AuthService__Server__TlsKeyPath=/etc/dms/tls/privkey.pem \
    AuthService__Backend__BaseUrl=http://127.0.0.1:8000 \
    AuthService__Backend__TokenFile=/etc/dms/identity/service.token

USER dms
EXPOSE 9443
ENTRYPOINT ["dotnet", "Dms.Identity.AuthService.dll"]
