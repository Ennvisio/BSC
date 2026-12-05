# Direct Ethernet setup: master PC and crew PC with one cable

For whoever sets up a NaviSuite master PC and crew PCs. It explains how to
connect a crew PC straight to the master PC with an Ethernet cable, with no
router, switch or internet, and optionally how the master PC can still reach
the cloud over Wi-Fi.

Works with the existing installers. Nothing extra is installed.

## 1. In short

1. Give both PCs a fixed address on the cable, with no gateway and no DNS.
2. Mark the master PC's cable connection as a **Private** network.
3. Only then install the server on the master PC.
4. Install the client on the crew PC, and connect by the master PC's address.

The order matters. The server installer writes the master PC's addresses into
its HTTPS certificate, and the client refuses an address the certificate does
not name.

## 2. What you need

- Two Windows 10 or 11 PCs, each with an Ethernet port.
- One standard Ethernet cable. Network cards made in the last fifteen years
  adapt to any cable; a special "crossover" cable is only needed for very old
  equipment.
- An administrator account on both PCs.
- Optional: Wi-Fi with internet on the master PC, for cloud sync (section 9).

## 3. How it fits together

```
  CREW PC                              MASTER PC
  Ethernet 192.168.50.20  <--cable-->  Ethernet 192.168.50.10   (crew traffic)
  NaviSuite client                     NaviSuite server
                                       Wi-Fi (optional)  ------>  internet, cloud sync
```

| | Master PC | Crew PC |
|---|---|---|
| IP address | `192.168.50.10` | `192.168.50.20` (a second crew PC: `.21`, and so on) |
| Subnet mask | `255.255.255.0` (prefix length 24) | `255.255.255.0` |
| Default gateway | empty | empty |
| DNS server | empty | empty |

These are examples. Any private range works, as long as:

- both PCs use the same first three numbers (here `192.168.50.`);
- each PC has a different last number;
- the range is not the one the master PC's Wi-Fi uses. If the Wi-Fi gives
  `192.168.0.x` or `192.168.1.x`, keep the cable on `192.168.50.x`.

Leave the gateway and DNS empty. The crew PC needs neither: it reaches the
master PC by its address, and the client finds the server by a broadcast on
the cable, not by name.

## 4. Master PC: fixed address

Do this **before** installing the NaviSuite server.

### With PowerShell (as administrator)

1. Find the name of the Ethernet connection:

       Get-NetAdapter

   It is usually `Ethernet`. Use the name shown in the `Name` column below.

2. Set the address (no gateway, no DNS):

       New-NetIPAddress -InterfaceAlias "Ethernet" -IPAddress 192.168.50.10 -PrefixLength 24

   If it says the address already exists, the connection already has a
   fixed address: check it with `Get-NetIPAddress -InterfaceAlias "Ethernet"`.

### Or with the Control Panel

1. Press `Win + R`, type `ncpa.cpl`, press Enter.
2. Right-click **Ethernet**, then **Properties**.
3. Select **Internet Protocol Version 4 (TCP/IPv4)**, then **Properties**.
4. Choose **Use the following IP address**: IP address `192.168.50.10`,
   subnet mask `255.255.255.0`, default gateway empty.
5. Choose **Use the following DNS server addresses** and leave both empty.
6. OK, then Close.

## 5. Master PC: make the cable connection Private

### Why Windows calls it Public

Windows names a network after its gateway. A cable with no gateway cannot be
identified, so Windows shows it as **"Unidentified network"** and, to be safe,
treats it as **Public**.

The NaviSuite installer opens the firewall for crew PCs on **Private** (and
company Domain) networks only, never on Public ones, so that a laptop in a
hotel or port does not offer the server to strangers. On a connection marked
Public, the crew PC therefore cannot reach the server, even with the cable
plugged in. The installer warns about this in its log but does not change it.

### How to set it (PowerShell, as administrator)

Plug the cable in first (with the crew PC switched on), so the connection is
active:

    Set-NetConnectionProfile -InterfaceAlias "Ethernet" -NetworkCategory Private

Check:

    Get-NetConnectionProfile

The Ethernet line must show `NetworkCategory : Private`.

On Windows 11 you can also use **Settings, Network & internet, Ethernet,
Network profile type, Private**.

Check it again after the first restart. If it shows Public again, repeat the
command.

The crew PC's connection does not need to be Private; it only makes outgoing
connections to the master PC.

## 6. Crew PC: fixed address

As in section 4, on the crew PC, with its own address:

    New-NetIPAddress -InterfaceAlias "Ethernet" -IPAddress 192.168.50.20 -PrefixLength 24

No gateway, no DNS.

## 7. Install the server, then test the cable

1. On the master PC, install the server as usual
   (`NaviSuite-Server-Setup.exe`, as administrator). Its certificate now
   includes `192.168.50.10`.
2. Note the finish page: the address, the **server fingerprint** and the
   client kit folder (`C:\NaviSuite\data\client-setup`).
3. On the crew PC, test the connection in PowerShell:

       Test-NetConnection 192.168.50.10 -Port 443

   `TcpTestSucceeded : True` means the cable, the addresses and the firewall
   are right.

4. Or in a browser on the crew PC, open:

       http://192.168.50.10/health

   It answers with a short text starting with `{` (the server's status).
   And `http://192.168.50.10/navisuite-ca.crt` offers a file to download
   (cancel it; it only proves the connection).

`ping 192.168.50.10` may get no answer. That is normal: Windows blocks ping by
default and the installer does not open it. Use the tests above instead.

| Test result | Likely cause |
|---|---|
| `TcpTestSucceeded : False` | The master PC's connection is Public (section 5), the addresses are not in the same range, or the cable is not connected |
| Works by address, but the client says the certificate is not made out to it | The address was set after installing the server (section 10) |

## 8. Install and connect the client

1. Copy both files from `C:\NaviSuite\data\client-setup` on the master PC
   to the crew PC (USB stick).
2. On the crew PC, run `NaviSuite-Client-Setup.exe` as administrator, from the
   folder that also holds `client-config.json`. That file pins the client to
   this server and its certificate.
3. Start **NaviSuite**. It finds the server by itself and opens the sign-in
   page at `https://192.168.50.10/`.

If it does not find the server:

1. In the client's menu, choose **Change server...**.
2. Under **Enter the server address**, type `192.168.50.10`.
3. Check that the fingerprint shown is the one on the master PC's finish page,
   then connect.

A browser at `https://192.168.50.10/` also works, but shows a certificate
warning, because the server uses the ship's own certificate. The client
trusts it; a browser does not. Crew should use the client.

## 9. Wi-Fi for internet on the master PC

The master PC can use the cable for the crew PCs and Wi-Fi for the internet at
the same time:

- Connect the master PC to Wi-Fi as usual. Its Wi-Fi gets an address, a
  gateway and DNS from the router.
- The cable has no gateway (section 4), so Windows sends all internet traffic,
  including cloud sync, over the Wi-Fi by itself. Nothing else to configure.
- Keep the cable on a different address range from the Wi-Fi (section 3).
- The Wi-Fi network can stay Public. The crew PCs reach the server over the
  cable, and a Public Wi-Fi keeps strangers on that Wi-Fi away from the
  server. Mark the Wi-Fi Private only if crew PCs should also connect over it.

Check from the master PC (PowerShell):

    Test-NetConnection <cloud address> -Port 443

for example `Test-NetConnection bsc-offline.sicl-bd.com -Port 443`. Then, in
an administrator Command Prompt:

    C:\NaviSuite\artisan.cmd sync:run
    C:\NaviSuite\artisan.cmd sync:status

If the cloud only lets known addresses in (as the test site does), the
Wi-Fi's public address must be on its list.

Without Wi-Fi or internet, everything on the cable keeps working. Sync waits
and retries by itself (after 30 seconds, then doubling up to every 30
minutes), and catches up when the internet is back. `sync:health` warns only
after 72 hours without a successful sync.

## 10. If the master PC's address changes later

Avoid it: crew PCs and bookmarks use the address. If it has to change:

1. Set the new address (section 4) and check the connection is still Private
   (section 5).
2. Renew the server's certificate so it names the new address. In PowerShell,
   as administrator:

       powershell -ExecutionPolicy Bypass -File C:\NaviSuite\app\deploy\windows\new-certificate.ps1 -RestartWeb

   Without this step, the nightly **NaviSuite Maintenance** task (02:30) does
   it, but until then crew PCs refuse the new address.

   The ship's own certificate authority stays the same, so the fingerprint
   does not change and crew PCs do not need to trust anything again.
3. Crew PCs usually find the server again by themselves within a few minutes.
   If one does not, use **Change server...** and type the new address
   (section 8). A client installed with `/LOCK` cannot change server; reinstall
   it with the new address (`/SERVER=<new address> /FINGERPRINT=<fingerprint>`).
4. To refresh the client kit in `C:\NaviSuite\data\client-setup` with the new
   address, run the server installer again on the master PC. It repairs the
   installation, keeps all data and writes a new kit.

## 11. Security notes

- Crew PCs only ever talk to the master PC over HTTPS (port 443) and, for
  discovery and the first trust step, plain HTTP (port 80) for `/health` and
  the certificate file only. Every other HTTP request is sent on to HTTPS.
- The database (MySQL) is never reachable from the cable: it listens on the
  master PC itself only (127.0.0.1), the installer stops if it does not, and a
  firewall rule blocks its ports on every network.
- The firewall lets crew PCs in only from the same address range
  (`LocalSubnet`), and only on Private or Domain networks.
