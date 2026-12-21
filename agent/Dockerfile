FROM golang:1.23-bookworm AS build
WORKDIR /src
COPY go.mod ./
COPY *.go ./
RUN CGO_ENABLED=0 go build -trimpath -ldflags="-s -w" -o /mikhmon-vpn-agent .

FROM debian:trixie-slim
RUN apt-get update \
 && apt-get install -y --no-install-recommends wireguard-tools wireguard-go openvpn nftables iproute2 ca-certificates curl netcat-openbsd conntrack \
 && apt-get clean \
 && rm -rf /var/lib/apt/lists/*
COPY --from=build /mikhmon-vpn-agent /usr/local/bin/mikhmon-vpn-agent
VOLUME ["/var/lib/mikhmon-vpn"]
ENTRYPOINT ["/usr/local/bin/mikhmon-vpn-agent"]
