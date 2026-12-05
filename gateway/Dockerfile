# DMS Gateway / branch relay. Build context: the gateway/ directory.
#   docker build -t dms-gateway .
#   docker run -d --name dms-relay -p 8443:8443 -v relay-data:/data -v ./certs:/certs:ro \
#     -e Gateway__Upstream__Url=https://dms.school.example -e Gateway__Upstream__CaPemPath=/certs/dms-internal-ca.pem \
#     -e Kestrel__Endpoints__Https__Url=https://0.0.0.0:8443 -e Kestrel__Endpoints__Https__Certificate__Path=/certs/relay.pfx \
#     -e Urls= dms-gateway
FROM mcr.microsoft.com/dotnet/sdk:8.0 AS build
WORKDIR /src
COPY Dms.Gateway.sln ./
COPY src/Dms.Gateway/Dms.Gateway.csproj src/Dms.Gateway/
COPY tests/Dms.Gateway.Tests/Dms.Gateway.Tests.csproj tests/Dms.Gateway.Tests/
RUN dotnet restore src/Dms.Gateway/Dms.Gateway.csproj -r linux-x64
COPY src/ src/
RUN dotnet publish src/Dms.Gateway/Dms.Gateway.csproj -c Release -r linux-x64 --self-contained true \
    -p:PublishSingleFile=false -p:PublishTrimmed=false -p:DebugType=none -o /out

# Distroless (chiseled Ubuntu: no shell, no package manager, non-root user "app").
FROM mcr.microsoft.com/dotnet/runtime-deps:8.0-jammy-chiseled
WORKDIR /app
COPY --from=build /out/ ./
ENV Gateway__StoragePath=/data \
    Urls=http://+:8080 \
    DOTNET_gcServer=0
VOLUME /data
EXPOSE 8080 8443
USER app
ENTRYPOINT ["/app/dms-gateway"]
