import socket
import time

sock = socket.create_connection(("10.77.0.9", 8291), 5)
sock.settimeout(2)
while True:
    sock.sendall(b"ping")
    if sock.recv(4) != b"ping":
        raise SystemExit(1)
    with open("/tmp/freeze-last", "w") as handle:
        handle.write(str(time.time()))
    time.sleep(1)
