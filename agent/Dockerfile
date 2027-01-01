# Base image dipin tag eksplisit plus digest index multi arch,
# dicek 2027-01-01 lewat docker buildx imagetools inspect tanpa pull.
# Digest membuat build tidak diam diam berubah saat tag bergerak.
# Memperbarui base image adalah keputusan sadar: inspect tag baru,
# ganti tag dan digest bersamaan, lalu uji agent dan VPN lab.
# Paket apt di bawah masih mengikuti repositori Debian 13 pada saat
# build, jadi digest base belum membuat seluruh isi image beku.
FROM golang:1.23.12-bookworm@sha256:167053a2bb901972bf2c1611f8f52c44d5fe7e762e5cab213708d82c421614db AS build
WORKDIR /src
COPY go.mod ./
COPY *.go ./
RUN CGO_ENABLED=0 go build -trimpath -ldflags="-s -w" -o /mikhmon-vpn-agent .

FROM debian:13-slim@sha256:faa19aad47c2bab02ff384beff2e98af8a452d6a089015a639b502e123d48979
RUN apt-get update \
 && apt-get install -y --no-install-recommends wireguard-tools wireguard-go openvpn nftables iproute2 ca-certificates curl netcat-openbsd conntrack \
 && apt-get clean \
 && rm -rf /var/lib/apt/lists/*
COPY --from=build /mikhmon-vpn-agent /usr/local/bin/mikhmon-vpn-agent
VOLUME ["/var/lib/mikhmon-vpn"]
ENTRYPOINT ["/usr/local/bin/mikhmon-vpn-agent"]
