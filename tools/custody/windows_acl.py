"""Read-only Windows DACL check for private rehearsal files and directories."""

import ctypes
from ctypes import wintypes
import os
import sys


def check_private(path):
    if os.name != "nt":
        raise OSError("Windows required")
    adv = ctypes.WinDLL("advapi32", use_last_error=True)
    kernel = ctypes.WinDLL("kernel32", use_last_error=True)
    ptr = ctypes.c_void_p

    def api(library, name, result, *arguments):
        function = getattr(library, name)
        function.restype, function.argtypes = result, list(arguments)
        return function

    process = api(kernel, "GetCurrentProcess", wintypes.HANDLE)
    close = api(kernel, "CloseHandle", wintypes.BOOL, wintypes.HANDLE)
    free = api(kernel, "LocalFree", ptr, ptr)
    token_open = api(adv, "OpenProcessToken", wintypes.BOOL, wintypes.HANDLE, wintypes.DWORD, ctypes.POINTER(wintypes.HANDLE))
    token_info = api(adv, "GetTokenInformation", wintypes.BOOL, wintypes.HANDLE, ctypes.c_int, ptr, wintypes.DWORD, ctypes.POINTER(wintypes.DWORD))
    sid_string = api(adv, "ConvertSidToStringSidW", wintypes.BOOL, ptr, ctypes.POINTER(wintypes.LPWSTR))
    security = api(adv, "GetNamedSecurityInfoW", wintypes.DWORD, wintypes.LPCWSTR, ctypes.c_int, wintypes.DWORD,
                   ctypes.POINTER(ptr), ptr, ctypes.POINTER(ptr), ptr, ctypes.POINTER(ptr))
    acl_info = api(adv, "GetAclInformation", wintypes.BOOL, ptr, ptr, wintypes.DWORD, ctypes.c_int)
    get_ace = api(adv, "GetAce", wintypes.BOOL, ptr, wintypes.DWORD, ctypes.POINTER(ptr))
    valid_sid = api(adv, "IsValidSid", wintypes.BOOL, ptr)
    sid_length = api(adv, "GetLengthSid", wintypes.DWORD, ptr)

    class AclSize(ctypes.Structure):
        _fields_ = [("count", wintypes.DWORD), ("used", wintypes.DWORD), ("free", wintypes.DWORD)]

    def sid_text(sid):
        if not sid or not valid_sid(sid):
            raise ValueError("invalid SID")
        value = wintypes.LPWSTR()
        if not sid_string(sid, ctypes.byref(value)):
            raise OSError(ctypes.get_last_error())
        try:
            return value.value
        finally:
            free(ctypes.cast(value, ptr))

    token = wintypes.HANDLE()
    if not token_open(process(), 8, ctypes.byref(token)):  # TOKEN_QUERY
        raise OSError(ctypes.get_last_error())
    try:
        size = wintypes.DWORD()
        token_info(token, 1, None, 0, ctypes.byref(size))  # TokenUser
        if not size.value:
            raise OSError(ctypes.get_last_error())
        data = ctypes.create_string_buffer(size.value)
        if not token_info(token, 1, data, size, ctypes.byref(size)):
            raise OSError(ctypes.get_last_error())
        current = sid_text(ctypes.cast(data, ctypes.POINTER(ptr))[0])
    finally:
        close(token)

    trusted = {current, "S-1-5-18", "S-1-5-32-544"}
    owner, acl, descriptor = ptr(), ptr(), ptr()
    status = security(str(path), 1, 5, ctypes.byref(owner), None, ctypes.byref(acl), None, ctypes.byref(descriptor))
    if status:
        raise OSError(status)
    try:
        if not acl or sid_text(owner) not in trusted:
            raise ValueError("private owner and DACL required")
        info = AclSize()
        if not acl_info(acl, ctypes.byref(info), ctypes.sizeof(info), 2) or not info.count:
            raise ValueError("invalid DACL")
        for index in range(info.count):
            ace = ptr()
            if not get_ace(acl, index, ctypes.byref(ace)):
                raise OSError(ctypes.get_last_error())
            header = ctypes.string_at(ace, 4)
            ace_type, ace_size = header[0], int.from_bytes(header[2:4], "little")
            if ace_type == 1:  # A deny ACE cannot grant access.
                continue
            if ace_type != 0 or ace_size < 12:  # Reject unknown or conditional ACEs.
                raise ValueError("unsupported DACL")
            sid = ptr(ace.value + 8)
            # OWNER RIGHTS applies only to the already-verified owner.
            if sid_text(sid) not in trusted | {"S-1-3-4"} or 8 + sid_length(sid) > ace_size:
                raise ValueError("shared DACL")
    finally:
        free(descriptor)


if __name__ == "__main__":
    try:
        if len(sys.argv) != 2:
            sys.exit(1)
        check_private(sys.argv[1])
    except (OSError, ValueError):
        sys.exit(1)
