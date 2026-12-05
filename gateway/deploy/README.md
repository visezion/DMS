# Deploying the DMS Gateway / branch relay

Full architecture, trust analysis and the server contract: `docs/strategy/AGENT_GATEWAY.md`.

## Build

    dotnet test gateway/Dms.Gateway.sln
    dotnet publish gateway/src/Dms.Gateway -p:PublishProfile=win-x64     # -> gateway/artifacts/win-x64/dms-gateway.exe
    dotnet publish gateway/src/Dms.Gateway -p:PublishProfile=linux-x64   # -> gateway/artifacts/linux-x64/dms-gateway
    docker build -t dms-gateway gateway/                                  # distroless (chiseled) image, non-root

## Linux (systemd)

See `dms-gateway.service` (header comment has the user/dir setup) and `gateway.env.sample`.

## Windows (service)

The binary detects the Windows service host (`UseWindowsService`). Run in an elevated prompt on the branch server:

    mkdir C:\DMS-Gateway ; copy the published folder there
    sc.exe create DmsGateway binPath= "C:\DMS-Gateway\dms-gateway.exe" start= delayed-auto obj= "NT AUTHORITY\LocalService"
    sc.exe description DmsGateway "DMS Gateway (branch relay)"
    sc.exe failure DmsGateway reset= 86400 actions= restart/5000/restart/5000/restart/30000
    setx /M Gateway__Upstream__Url https://dms.school.example
    setx /M Gateway__StoragePath D:\DMS-Gateway\data
    :: environment variables or C:\DMS-Gateway\appsettings.json; give LocalService modify rights on the data folder only
    icacls D:\DMS-Gateway\data /grant "NT AUTHORITY\LocalService:(OI)(CI)M"
    netsh advfirewall firewall add rule name="DMS Gateway" dir=in action=allow protocol=TCP localport=8443
    sc.exe start DmsGateway

Remove: `sc.exe stop DmsGateway & sc.exe delete DmsGateway`. Do not run this on a machine whose protection mode would wipe `D:\DMS-Gateway\data`
on reboot (the queue and the cache must live on a disk that is not restored on restart).

## Configuration

Everything under the `Gateway` section of `appsettings.json` or as `Gateway__Section__Key` environment variables (see `GatewayOptions.cs`).
Listen URLs and TLS: Kestrel configuration (`appsettings.tls.sample.json`, or `Urls` / `Kestrel__Endpoints__*`). Agents must reach the relay over HTTPS with a
certificate from the internal CA (the agent pins that CA).

Health: `GET /_relay/healthz`. Queue and cache status for the operator: `GET /_relay/status` from the relay computer only (loopback).
