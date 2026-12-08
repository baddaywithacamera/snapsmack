"""Windows IPC for selecting an action in the shared authorization form.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the canonical Python SNAPSMACK EOF marker.
"""

ACTIONS = ("preview", "publish", "signed-release", "restore-updater")

#: Prefix for an action naming an operation that was approved SEPARATELY --
#: a regular-file restore, a settings write -- rather than one of the four
#: fixed buttons above. (SS-1656)
PENDING_PREFIX = "pending-"


def pending_action(operation_id):
    """The action name for a separately approved operation. (SS-1656)

    WHY THIS EXISTS. ACTIONS was a fixed tuple of four, so the shared form
    could only ever offer those four. A separately approved regular-file
    restore -- the FAQ repair -- had no name here, could not be selected, and
    needed a DEDICATED authorization form built for it. That is a second
    launcher for one file, and it is what the ticket is about.

    SELECTING IS NOT AUTHORIZING, and that distinction is the whole reason
    this is safe. The TOTP authorizes. An operation is approved, and lands in
    the set the form reads, before any of this. All a selection does is say
    which of the ALREADY-APPROVED operations the operator is pointing at. An
    id naming nothing has nothing to select, so it does nothing.

    THE ID IS VALIDATED TO 64 LOWERCASE HEX AND NOTHING ELSE, because it
    becomes part of the name of a Windows kernel object. The objects live in
    this user's own namespace under a DACL granting only this user, so this is
    not the last line of defence -- but a name assembled from an arbitrary
    string is how a backslash in the wrong place stops being theoretical, and
    an operation id is a digest already. There is no case for allowing more.
    """
    # A LOWERCASE CHECK USED TO SIT HERE AND A MUTANT SHOWED IT WAS DEAD.
    # Removing `text != text.lower()` left every test green, and it had to:
    # an uppercase character in a hex string is A-F, and the charset below has
    # no uppercase in it, so the charset check already refuses everything the
    # case check would have. Two conditions where one of them can never be
    # the one that fires is a branch nobody can test, which in this repo is
    # where faults go to hide. Uppercase is still refused, and the test for
    # that is unchanged -- what is gone is the redundant way of refusing it.
    text = str(operation_id or "").strip()
    if len(text) != 64 or any(c not in "0123456789abcdef" for c in text):
        raise ValueError(
            "a pending action is named by its operation's 64-character "
            "lowercase sha256 and by nothing else; got %r" % (operation_id,))
    return PENDING_PREFIX + text


def pending_operation_id(action):
    """The operation id inside a pending action name, or None if it is not one.

    So a caller can tell a pending selection from one of the four fixed
    actions without string-slicing at every call site and getting it subtly
    different in one of them.
    """
    text = str(action or "")
    if not text.startswith(PENDING_PREFIX):
        return None
    candidate = text[len(PENDING_PREFIX):]
    try:
        pending_action(candidate)
    except ValueError:
        return None
    return candidate


class LauncherSignals:
    """Pass action selections through Windows objects owned by this user.

    `pending` names operations approved separately from the four fixed
    actions. Each gets an event of its own, so the form can offer the exact
    approved operation instead of sending the operator to a second launcher.
    """

    def __init__(self, pending=()):
        import ntsecuritycon
        import pywintypes
        import win32api
        import win32event
        import win32security

        token = win32security.OpenProcessToken(win32api.GetCurrentProcess(), win32security.TOKEN_QUERY)
        try:
            user, _attributes = win32security.GetTokenInformation(token, win32security.TokenUser)
        finally:
            token.Close()
        permissions = win32security.ACL()
        permissions.AddAccessAllowedAce(win32security.ACL_REVISION, ntsecuritycon.GENERIC_ALL, user)
        security = pywintypes.SECURITY_ATTRIBUTES()
        security.SECURITY_DESCRIPTOR.SetSecurityDescriptorDacl(1, permissions, 0)
        prefix = "Local\\SnapSmackProxVox-" + win32security.ConvertSidToStringSid(user)

        # VALIDATED BEFORE ANY KERNEL OBJECT IS MADE, not as each one is made.
        # A bad id half way through the list would otherwise leave the earlier
        # events created and the object owning them half built, and close() is
        # only reached from the except below.
        names = list(ACTIONS) + [pending_action(p) for p in pending]
        # ORDER IS KEPT and duplicates are dropped. CreateEvent on a name that
        # already exists returns a HANDLE TO THE SAME EVENT and sets the
        # last-error that `already_open` reads from the MUTEX -- so a repeated
        # id would quietly give two dict entries pointing at one event, and
        # draining one would drain the other.
        self._actions = list(dict.fromkeys(names))

        self._win32event = win32event
        self._events = {}
        self._mutex = None
        try:
            for action in self._actions:
                self._events[action] = win32event.CreateEvent(security, False, False, f"{prefix}-{action}")
            self._mutex = win32event.CreateMutex(security, False, prefix)
            self.already_open = win32api.GetLastError() == 183
        except BaseException:
            self.close()
            raise

    @property
    def actions(self):
        """Every action this instance can carry: the fixed four, then pending."""
        return tuple(self._actions)

    def select(self, action):
        """Point at one action. REFUSES a name this instance does not carry.

        It used to raise KeyError straight out of the dict. With pending
        operations in the mix that becomes a likely mistake rather than a
        programming slip -- an operation can be approved in one process and
        selected in another -- so it says what went wrong.
        """
        if action not in self._events:
            raise KeyError(
                "%r is not an action this form carries. It has: %s"
                % (action, ", ".join(self._actions)))
        self._win32event.SetEvent(self._events[action])

    def selections(self):
        for action, event in self._events.items():
            if self._win32event.WaitForSingleObject(event, 0) == self._win32event.WAIT_OBJECT_0:
                yield action

    def close(self):
        for event in self._events.values():
            event.Close()
        self._events.clear()
        if self._mutex is not None:
            self._mutex.Close()
            self._mutex = None


# ===== SNAPSMACK EOF =====
