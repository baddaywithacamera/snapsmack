# PROTECT YOUR PACKAGE on the offline Mint laptop

This kit packages and signs a test draft. The two manifests are marked **TEST DRAFT**. Native Mint, the physical IronKeys, and the online publication path are still to be verified. Do the first run with a disposable key.

## What lives where

| Place | Contents |
| --- | --- |
| Mint laptop disk | Mint, the local PTP program, and public verification information. |
| Ordinary carry stick | Input Git bundle and the ZIP and manifests to take back to the online computer. This stick holds no private key. |
| IronKey 1 | Working private key, unlocked only for signing. Use its read-only mode when signing. |
| IronKeys 2 and 3 | Separate private-key backups stored in the home fire safe. |
| Two ordinary bank sticks | Keep only independently encrypted backup copies here. The passphrase belongs somewhere separate. Confirm the encryption and recovery procedure before writing either bank copy. |

The online machine prepares the data-only bundle and supplies the reviewed tag and full commit through a separate trusted handoff. It receives the draft ZIP and manifests for inspection. A public key or its fingerprint may travel between machines. Never put a private key on the carry stick, on the online computer, or in a chat.

## First run with a disposable key

1. While connected on Mint, install **Git**, **python3-nacl**, **php-cli**, and **php-zip** from Software Manager, or run `sudo apt install git python3-nacl php-cli php-zip`. Extract this kit onto the Mint disk. Keep any ordinary carry and disposable USB paths handy in Files. Disconnect Ethernet and Wi-Fi before unlocking any actual key.
2. Copy the included `mint-rehearsal.bundle` to the ordinary carry stick. Use a **different USB stick** for the test key. Punch the IronKey code **before plugging it in**. Sean creates the disposable key on the test stick himself with the following in Terminal, replacing the path inside the quotes. This prints only the disposable **public** key and refuses to overwrite an existing file.

   ```bash
   python3 - "/media/YOURNAME/TEST_STICK" <<'PY'
   import sys
   from pathlib import Path
   from nacl.signing import SigningKey

   test_key = SigningKey.generate()
   with (Path(sys.argv[1]) / "release-ed25519.hex").open("xb") as file:
       file.write(bytes(test_key).hex().encode("ascii") + b"\n")
   print(bytes(test_key.verify_key).hex())
   PY
   ```

3. Set the IronKey to its own read-only mode. The launcher requires the operating system's read-only mount flag. Check with `findmnt -T "/media/YOURNAME/TEST_STICK" -o OPTIONS`. If you need to remount the test volume, run `sudo mount -o remount,ro "/media/YOURNAME/TEST_STICK"`. The list should show `ro`. Keep the key stick mounted only once and verify there is no second writable mount. Disable swap with `sudo swapoff -a` before starting the launcher and keep the laptop from hibernating during signing.
4. In the extracted kit folder, run the command below. Replace both USB paths and `PUBLIC_HEX` with the disposable public key from step 2. There are no Git commands to run on the laptop.

   ```bash
   python3 ptp_offline.py \
     --bundle "/media/YOURNAME/CARRY/mint-rehearsal.bundle" \
     --tag v0.0.1D --commit THE_REHEARSAL_SHA_FROM_THE_KIT \
     --output "/media/YOURNAME/CARRY" \
     --key-dir "/media/YOURNAME/TEST_STICK" \
     --public-key PUBLIC_HEX --key-id mint-rehearsal --classical-draft --sequence 1
   ```

5. The launcher prints whether Mint sees the key stick as USB and whether its mount is read-only. Take a screenshot of the two confirmation lines if you want to share the result. The carry stick should now have a **ptp-draft-blog-0.0.1D** folder with the ZIP and both draft manifests. The key remains on the key stick. Continue with the skin draft in the [Mint rehearsal checklist](../../claude/mint-packager-rehearsal-checklist.txt) before ejecting the sticks. Keep both outputs for test verification only.

## Before the first production signing

- Sean and PM must settle the signing identity and transition from the public key already trusted by installed sites. A newly generated key is a different signing identity. Keep the existing signer in place until the successor key has been authorized, trusted and verified through the separate online inspector.
- Once that is approved, Sean generates or imports the production key on the offline laptop with the working IronKey as the only write destination. For Ed25519 this application reads a 32-byte seed or 64-byte libsodium secret as hex from `release-ed25519.hex`; the expected 32-byte public key is supplied separately at signing time. Do not reuse the disposable key.
- If the release requires hybrid signing, the working IronKey also carries `release-slh-dsa-192s.hex`, and the launcher requires the expected public key with `--pq-public-key`. The rehearsal above explicitly chooses an Ed25519-only draft. The production hybrid key ceremony and trust transition remain open.
- Make and verify the two physically separated classes of backup before relying on the new signer. Use the private keys only on the offline machine. Test restoration and compare the recovered **public** fingerprints.
- A separate owner-approved publication flow verifies the package against the reviewed source and current trust policy with public keys only. The rehearsal launcher has no upload, key generation or production-promotion function.

<!-- ===== SNAPSMACK EOF ===== -->
