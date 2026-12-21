import socket
import threading

server = socket.socket()
server.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
server.bind(("0.0.0.0", 8291))
server.listen(5)

def handle(client):
    while True:
        data = client.recv(1024)
        if not data:
            return
        client.sendall(data)

while True:
    client, _ = server.accept()
    threading.Thread(target=handle, args=(client,), daemon=True).start()
