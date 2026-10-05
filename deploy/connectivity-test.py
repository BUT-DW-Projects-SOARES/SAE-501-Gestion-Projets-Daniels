import socket


def probe(host, port, label):
    try:
        s = socket.create_connection((host, port), timeout=6)
        try:
            banner = s.recv(80).decode("utf-8", "replace").strip()
        except Exception:
            banner = ""
        print("%-30s %s:%-5d  OPEN    banner=%r" % (label, host, port, banner[:45]))
        s.close()
    except Exception as e:
        print("%-30s %s:%-5d  FAIL    %s: %s" % (label, host, port, type(e).__name__, e))


print("=== runner -> targets (firewall check) ===")
probe("git.unistra.fr", 443, "CONTROL (runner->gitlab)")
probe("srv.mmi-unistra.fr", 22, "PLESK SSH 22 (was blocked)")
probe("srv.mmi-unistra.fr", 443, "PLESK HTTPS 443 (was blocked)")
probe("soares.etu.mmi-unistra.fr", 443, "WEB subdomain")
print("=== end ===")
