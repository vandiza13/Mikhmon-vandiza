FROM debian:trixie-slim
RUN apt-get update \
 && apt-get install -y --no-install-recommends wireguard-tools wireguard-go openvpn iproute2 iputils-ping netcat-openbsd procps python3 ca-certificates \
 && apt-get clean \
 && rm -rf /var/lib/apt/lists/*
COPY echo.py freeze_client.py /usr/local/bin/
