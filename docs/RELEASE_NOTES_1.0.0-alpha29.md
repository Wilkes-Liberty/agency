# Agency 1.0.0-alpha29

This prerelease moves the reviewed OpenID Connect binding-writer pin to
3.0.0-alpha11 and archives pending notes already on `1.x`.

## OpenID Connect 3.0.0-alpha11 BindingHistory pin

`BindingHistory` treats OpenID Connect 3.0.0-alpha11 as the reviewed writer
and refreshes writer hashes. Hosts that already qualified against alpha9 must
requalify. Logout coverage follows alpha11's `user.logout` path.

## Upgrade

Requirements match 1.0.0-alpha28 plus the OpenID Connect alpha11 writer
requalification. Host cold pins (webcms#2169) can move to this exact release
after the tag exists.

The full list of changes is in [CHANGELOG.md](../CHANGELOG.md).
