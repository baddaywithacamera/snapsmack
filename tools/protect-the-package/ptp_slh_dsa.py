# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.
"""
PROTECT THE PACKAGE (PTP) — Pure-Python FIPS 205 SLH-DSA-SHA2-192s (SS-1523 / SS-1842).

Stateless hash-based post-quantum signatures using only SHA-256 and SHA-512
from Python's standard library (zero external binaries or lattice assumptions).

Parameter set SLH-DSA-SHA2-192s (NIST FIPS 205 Table 2, Category 3):
  n = 24, h = 63, d = 7, h' = 9, a = 14, k = 17, lg_w = 4 (w = 16), m = 39
  Public key: 48 bytes | Secret key: 96 bytes | Signature: 16,224 bytes
"""

from __future__ import annotations

import hashlib
import hmac
from typing import List, Tuple

N = 24
H = 63
D = 7
H_PRIME = 9
A = 14
K = 17
LG_W = 4
W = 16
LEN1 = 48
LEN2 = 3
LEN = 51
M_BYTES = 39

PK_BYTES = 2 * N          # 48
SK_BYTES = 4 * N          # 96
SIG_BYTES = (1 + K * (1 + A) + H + D * LEN) * N  # 16,224

_PAD_256 = b"\x00" * (64 - N)
_PAD_512 = b"\x00" * (128 - N)

WOTS_HASH = 0
WOTS_PK = 1
TREE = 2
FORS_TREE = 3
FORS_ROOTS = 4
WOTS_PRF = 5
FORS_PRF = 6


class ADRS:
    """32-byte FIPS 205 Address structure with 22-byte SHA2 compressed view."""

    __slots__ = ("_buf",)

    def __init__(self) -> None:
        self._buf = bytearray(32)

    def copy(self) -> "ADRS":
        out = ADRS()
        out._buf[:] = self._buf
        return out

    def set_layer_address(self, layer: int) -> None:
        self._buf[0:4] = layer.to_bytes(4, "big")

    def set_tree_address(self, tree: int) -> None:
        self._buf[4:16] = tree.to_bytes(12, "big")

    def set_type_and_clear(self, typ: int) -> None:
        self._buf[16:20] = typ.to_bytes(4, "big")
        self._buf[20:32] = b"\x00" * 12

    def set_key_pair_address(self, kp: int) -> None:
        self._buf[20:24] = kp.to_bytes(4, "big")

    def get_key_pair_address(self) -> int:
        return int.from_bytes(self._buf[20:24], "big")

    def set_chain_address(self, chain: int) -> None:
        self._buf[24:28] = chain.to_bytes(4, "big")

    def set_tree_height(self, height: int) -> None:
        self._buf[24:28] = height.to_bytes(4, "big")

    def set_hash_address(self, ha: int) -> None:
        self._buf[28:32] = ha.to_bytes(4, "big")

    def set_tree_index(self, idx: int) -> None:
        self._buf[28:32] = idx.to_bytes(4, "big")

    def get_tree_index(self) -> int:
        return int.from_bytes(self._buf[28:32], "big")

    def compressed(self) -> bytes:
        b = self._buf
        return bytes(b[3:4] + b[8:16] + b[19:20] + b[20:32])


def _mgf1_sha512(seed: bytes, length: int) -> bytes:
    out = bytearray()
    counter = 0
    while len(out) < length:
        out.extend(hashlib.sha512(seed + counter.to_bytes(4, "big")).digest())
        counter += 1
    return bytes(out[:length])


def _prf_msg(sk_prf: bytes, opt_rand: bytes, msg: bytes) -> bytes:
    return hmac.new(sk_prf, opt_rand + msg, hashlib.sha512).digest()[:N]


def _h_msg(r: bytes, pk_seed: bytes, pk_root: bytes, msg: bytes) -> bytes:
    digest = hashlib.sha512(r + pk_seed + pk_root + msg).digest()
    return _mgf1_sha512(r + pk_seed + digest, M_BYTES)


def _prf(pk_seed: bytes, sk_seed: bytes, adrs: ADRS) -> bytes:
    return hashlib.sha256(pk_seed + _PAD_256 + adrs.compressed() + sk_seed).digest()[:N]


def _f(pk_seed: bytes, adrs: ADRS, m1: bytes) -> bytes:
    return hashlib.sha256(pk_seed + _PAD_256 + adrs.compressed() + m1).digest()[:N]


def _h(pk_seed: bytes, adrs: ADRS, m2: bytes) -> bytes:
    return hashlib.sha512(pk_seed + _PAD_512 + adrs.compressed() + m2).digest()[:N]


def _t_l(pk_seed: bytes, adrs: ADRS, ml: bytes) -> bytes:
    return hashlib.sha512(pk_seed + _PAD_512 + adrs.compressed() + ml).digest()[:N]


def _base_2b(x: bytes, b: int, out_len: int) -> List[int]:
    in_idx = 0
    bits = 0
    total = 0
    mask = (1 << b) - 1
    out: List[int] = []
    for _ in range(out_len):
        while bits < b:
            total = (total << 8) + x[in_idx]
            in_idx += 1
            bits += 8
        bits -= b
        out.append((total >> bits) & mask)
    return out


def _chain(x: bytes, i: int, s: int, pk_seed: bytes, adrs: ADRS) -> bytes:
    tmp = x
    a = adrs.copy()
    for j in range(i, i + s):
        a.set_hash_address(j)
        tmp = _f(pk_seed, a, tmp)
    return tmp


def _wots_pk_gen(sk_seed: bytes, pk_seed: bytes, adrs: ADRS) -> bytes:
    sk_adrs = adrs.copy()
    sk_adrs.set_type_and_clear(WOTS_PRF)
    sk_adrs.set_key_pair_address(adrs.get_key_pair_address())
    a = adrs.copy()
    tmp = bytearray()
    for i in range(LEN):
        sk_adrs.set_chain_address(i)
        sk = _prf(pk_seed, sk_seed, sk_adrs)
        a.set_chain_address(i)
        tmp.extend(_chain(sk, 0, W - 1, pk_seed, a))
    pk_adrs = adrs.copy()
    pk_adrs.set_type_and_clear(WOTS_PK)
    pk_adrs.set_key_pair_address(adrs.get_key_pair_address())
    return _t_l(pk_seed, pk_adrs, bytes(tmp))


def _wots_sign(msg: bytes, sk_seed: bytes, pk_seed: bytes, adrs: ADRS) -> bytes:
    msg_vals = _base_2b(msg, LG_W, LEN1)
    csum = sum(W - 1 - v for v in msg_vals) << ((8 - ((LEN2 * LG_W) % 8)) % 8)
    csum_bytes = csum.to_bytes((LEN2 * LG_W + 7) // 8, "big")
    msg_vals.extend(_base_2b(csum_bytes, LG_W, LEN2))

    sk_adrs = adrs.copy()
    sk_adrs.set_type_and_clear(WOTS_PRF)
    sk_adrs.set_key_pair_address(adrs.get_key_pair_address())
    a = adrs.copy()
    sig = bytearray()
    for i in range(LEN):
        sk_adrs.set_chain_address(i)
        sk = _prf(pk_seed, sk_seed, sk_adrs)
        a.set_chain_address(i)
        sig.extend(_chain(sk, 0, msg_vals[i], pk_seed, a))
    return bytes(sig)


def _wots_pk_from_sig(sig: bytes, msg: bytes, pk_seed: bytes, adrs: ADRS) -> bytes:
    msg_vals = _base_2b(msg, LG_W, LEN1)
    csum = sum(W - 1 - v for v in msg_vals) << ((8 - ((LEN2 * LG_W) % 8)) % 8)
    csum_bytes = csum.to_bytes((LEN2 * LG_W + 7) // 8, "big")
    msg_vals.extend(_base_2b(csum_bytes, LG_W, LEN2))

    a = adrs.copy()
    tmp = bytearray()
    for i in range(LEN):
        a.set_chain_address(i)
        part = sig[i * N : (i + 1) * N]
        tmp.extend(_chain(part, msg_vals[i], W - 1 - msg_vals[i], pk_seed, a))
    pk_adrs = adrs.copy()
    pk_adrs.set_type_and_clear(WOTS_PK)
    pk_adrs.set_key_pair_address(adrs.get_key_pair_address())
    return _t_l(pk_seed, pk_adrs, bytes(tmp))


def _xmss_node(sk_seed: bytes, i: int, z: int, pk_seed: bytes, adrs: ADRS) -> bytes:
    if z == 0:
        a = adrs.copy()
        a.set_type_and_clear(WOTS_HASH)
        a.set_key_pair_address(i)
        return _wots_pk_gen(sk_seed, pk_seed, a)
    lnode = _xmss_node(sk_seed, 2 * i, z - 1, pk_seed, adrs)
    rnode = _xmss_node(sk_seed, 2 * i + 1, z - 1, pk_seed, adrs)
    a = adrs.copy()
    a.set_type_and_clear(TREE)
    a.set_tree_height(z)
    a.set_tree_index(i)
    return _h(pk_seed, a, lnode + rnode)


def _xmss_sign(msg: bytes, sk_seed: bytes, idx: int, pk_seed: bytes, adrs: ADRS) -> bytes:
    auth = bytearray()
    for j in range(H_PRIME):
        k = (idx >> j) ^ 1
        auth.extend(_xmss_node(sk_seed, k, j, pk_seed, adrs))
    a = adrs.copy()
    a.set_type_and_clear(WOTS_HASH)
    a.set_key_pair_address(idx)
    sig = _wots_sign(msg, sk_seed, pk_seed, a)
    return sig + bytes(auth)


def _xmss_pk_from_sig(idx: int, sig_xmss: bytes, msg: bytes, pk_seed: bytes, adrs: ADRS) -> bytes:
    a = adrs.copy()
    a.set_type_and_clear(WOTS_HASH)
    a.set_key_pair_address(idx)
    sig_wots = sig_xmss[: LEN * N]
    auth = sig_xmss[LEN * N :]
    node0 = _wots_pk_from_sig(sig_wots, msg, pk_seed, a)

    t_adrs = adrs.copy()
    t_adrs.set_type_and_clear(TREE)
    t_adrs.set_tree_index(idx)
    for k in range(H_PRIME):
        t_adrs.set_tree_height(k + 1)
        auth_k = auth[k * N : (k + 1) * N]
        if (idx >> k) & 1 == 0:
            t_adrs.set_tree_index(t_adrs.get_tree_index() // 2)
            node0 = _h(pk_seed, t_adrs, node0 + auth_k)
        else:
            t_adrs.set_tree_index((t_adrs.get_tree_index() - 1) // 2)
            node0 = _h(pk_seed, t_adrs, auth_k + node0)
    return node0


def _ht_sign(msg: bytes, sk_seed: bytes, pk_seed: bytes, idx_tree: int, idx_leaf: int) -> bytes:
    adrs = ADRS()
    adrs.set_tree_address(idx_tree)
    sig_tmp = _xmss_sign(msg, sk_seed, idx_leaf, pk_seed, adrs)
    sig_ht = bytearray(sig_tmp)
    root = _xmss_pk_from_sig(idx_leaf, sig_tmp, msg, pk_seed, adrs)
    mask_leaf = (1 << H_PRIME) - 1
    for j in range(1, D):
        idx_leaf = idx_tree & mask_leaf
        idx_tree >>= H_PRIME
        adrs = ADRS()
        adrs.set_layer_address(j)
        adrs.set_tree_address(idx_tree)
        sig_tmp = _xmss_sign(root, sk_seed, idx_leaf, pk_seed, adrs)
        sig_ht.extend(sig_tmp)
        if j < D - 1:
            root = _xmss_pk_from_sig(idx_leaf, sig_tmp, root, pk_seed, adrs)
    return bytes(sig_ht)


def _ht_verify(msg: bytes, sig_ht: bytes, pk_seed: bytes, idx_tree: int, idx_leaf: int, pk_root: bytes) -> bool:
    xmss_len = (LEN + H_PRIME) * N
    adrs = ADRS()
    adrs.set_tree_address(idx_tree)
    node = _xmss_pk_from_sig(idx_leaf, sig_ht[:xmss_len], msg, pk_seed, adrs)
    mask_leaf = (1 << H_PRIME) - 1
    for j in range(1, D):
        idx_leaf = idx_tree & mask_leaf
        idx_tree >>= H_PRIME
        adrs = ADRS()
        adrs.set_layer_address(j)
        adrs.set_tree_address(idx_tree)
        sig_tmp = sig_ht[j * xmss_len : (j + 1) * xmss_len]
        node = _xmss_pk_from_sig(idx_leaf, sig_tmp, node, pk_seed, adrs)
    return node == pk_root


def _fors_sk_gen(sk_seed: bytes, pk_seed: bytes, adrs: ADRS, idx: int) -> bytes:
    sk_adrs = adrs.copy()
    sk_adrs.set_type_and_clear(FORS_PRF)
    sk_adrs.set_key_pair_address(adrs.get_key_pair_address())
    sk_adrs.set_tree_index(idx)
    return _prf(pk_seed, sk_seed, sk_adrs)


def _fors_node(sk_seed: bytes, i: int, z: int, pk_seed: bytes, adrs: ADRS) -> bytes:
    if z == 0:
        sk = _fors_sk_gen(sk_seed, pk_seed, adrs, i)
        a = adrs.copy()
        a.set_tree_height(0)
        a.set_tree_index(i)
        return _f(pk_seed, a, sk)
    lnode = _fors_node(sk_seed, 2 * i, z - 1, pk_seed, adrs)
    rnode = _fors_node(sk_seed, 2 * i + 1, z - 1, pk_seed, adrs)
    a = adrs.copy()
    a.set_tree_height(z)
    a.set_tree_index(i)
    return _h(pk_seed, a, lnode + rnode)


def _fors_sign(md: bytes, sk_seed: bytes, pk_seed: bytes, adrs: ADRS) -> bytes:
    indices = _base_2b(md, A, K)
    sig = bytearray()
    for i in range(K):
        sig.extend(_fors_sk_gen(sk_seed, pk_seed, adrs, i * (1 << A) + indices[i]))
        for j in range(A):
            s = (indices[i] >> j) ^ 1
            sig.extend(_fors_node(sk_seed, i * (1 << (A - j)) + s, j, pk_seed, adrs))
    return bytes(sig)


def _fors_pk_from_sig(sig_fors: bytes, md: bytes, pk_seed: bytes, adrs: ADRS) -> bytes:
    indices = _base_2b(md, A, K)
    roots = bytearray()
    stride = (1 + A) * N
    for i in range(K):
        chunk = sig_fors[i * stride : (i + 1) * stride]
        sk = chunk[:N]
        auth = chunk[N:]
        a = adrs.copy()
        a.set_tree_height(0)
        idx = i * (1 << A) + indices[i]
        a.set_tree_index(idx)
        node0 = _f(pk_seed, a, sk)
        for j in range(A):
            a.set_tree_height(j + 1)
            auth_j = auth[j * N : (j + 1) * N]
            if (indices[i] >> j) & 1 == 0:
                a.set_tree_index(a.get_tree_index() // 2)
                node0 = _h(pk_seed, a, node0 + auth_j)
            else:
                a.set_tree_index((a.get_tree_index() - 1) // 2)
                node0 = _h(pk_seed, a, auth_j + node0)
        roots.extend(node0)
    pk_adrs = adrs.copy()
    pk_adrs.set_type_and_clear(FORS_ROOTS)
    pk_adrs.set_key_pair_address(adrs.get_key_pair_address())
    return _t_l(pk_seed, pk_adrs, bytes(roots))


def _split_digest(digest: bytes) -> Tuple[bytes, int, int]:
    ka_bytes = (K * A + 7) // 8          # 30
    tree_bytes = (H - H_PRIME + 7) // 8  # 7
    leaf_bytes = (H_PRIME + 7) // 8      # 2
    md = digest[:ka_bytes]
    tmp_tree = digest[ka_bytes : ka_bytes + tree_bytes]
    tmp_leaf = digest[ka_bytes + tree_bytes : ka_bytes + tree_bytes + leaf_bytes]
    idx_tree = int.from_bytes(tmp_tree, "big") & ((1 << (H - H_PRIME)) - 1)
    idx_leaf = int.from_bytes(tmp_leaf, "big") & ((1 << H_PRIME) - 1)
    return md, idx_tree, idx_leaf


def keygen_from_seeds(sk_seed: bytes, sk_prf: bytes, pk_seed: bytes) -> Tuple[bytes, bytes]:
    """Derive a deterministic SLH-DSA-SHA2-192s (sk, pk) pair from 3 x 24B seeds."""
    if len(sk_seed) != N or len(sk_prf) != N or len(pk_seed) != N:
        raise ValueError(f"Seeds must each be {N} bytes.")
    adrs = ADRS()
    adrs.set_layer_address(D - 1)
    pk_root = _xmss_node(sk_seed, 0, H_PRIME, pk_seed, adrs)
    pk = pk_seed + pk_root
    sk = sk_seed + sk_prf + pk_seed + pk_root
    return sk, pk


def slh_sign(message: bytes, secret_key: bytes, *, ctx: bytes = b"", add_rand: bytes | None = None) -> bytes:
    """FIPS 205 Algorithm 22: pure SLH-DSA sign (empty context by default)."""
    if len(secret_key) != SK_BYTES:
        raise ValueError(f"SLH-DSA-SHA2-192s secret key must be {SK_BYTES} bytes, got {len(secret_key)}.")
    if len(ctx) > 255:
        raise ValueError("Context string exceeds 255 bytes.")
    m_prime = b"\x00" + bytes([len(ctx)]) + ctx + message
    sk_seed = secret_key[0:N]
    sk_prf = secret_key[N : 2 * N]
    pk_seed = secret_key[2 * N : 3 * N]
    pk_root = secret_key[3 * N : 4 * N]

    opt_rand = add_rand if add_rand is not None else pk_seed
    if len(opt_rand) != N:
        raise ValueError(f"opt_rand must be {N} bytes.")

    r = _prf_msg(sk_prf, opt_rand, m_prime)
    digest = _h_msg(r, pk_seed, pk_root, m_prime)
    md, idx_tree, idx_leaf = _split_digest(digest)

    adrs = ADRS()
    adrs.set_tree_address(idx_tree)
    adrs.set_type_and_clear(FORS_TREE)
    adrs.set_key_pair_address(idx_leaf)

    sig_fors = _fors_sign(md, sk_seed, pk_seed, adrs)
    pk_fors = _fors_pk_from_sig(sig_fors, md, pk_seed, adrs)
    sig_ht = _ht_sign(pk_fors, sk_seed, pk_seed, idx_tree, idx_leaf)
    return r + sig_fors + sig_ht


def slh_verify(message: bytes, signature: bytes, public_key: bytes, *, ctx: bytes = b"") -> bool:
    """FIPS 205 Algorithm 24: pure SLH-DSA verify (empty context by default)."""
    if len(public_key) != PK_BYTES or len(signature) != SIG_BYTES or len(ctx) > 255:
        return False
    m_prime = b"\x00" + bytes([len(ctx)]) + ctx + message
    pk_seed = public_key[:N]
    pk_root = public_key[N:]

    r = signature[:N]
    fors_end = N + K * (1 + A) * N
    sig_fors = signature[N:fors_end]
    sig_ht = signature[fors_end:]

    digest = _h_msg(r, pk_seed, pk_root, m_prime)
    md, idx_tree, idx_leaf = _split_digest(digest)

    adrs = ADRS()
    adrs.set_tree_address(idx_tree)
    adrs.set_type_and_clear(FORS_TREE)
    adrs.set_key_pair_address(idx_leaf)

    pk_fors = _fors_pk_from_sig(sig_fors, md, pk_seed, adrs)
    return _ht_verify(pk_fors, sig_ht, pk_seed, idx_tree, idx_leaf, pk_root)
# ===== SNAPSMACK EOF =====
