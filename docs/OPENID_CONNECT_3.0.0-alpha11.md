# OpenID Connect 3.0.0-alpha11 binding-writer review

**Observed review**, then an operator pin move. On 2026-12-12 the operator
moved the reviewed OpenID Connect reference from **3.0.0-alpha9** to
**3.0.0-alpha11** and requalified. This record does not approve a later
unreviewed 3.0.0-alpha release, a host Composer constraint change outside this
package, or production qualification.

Host adoption: [webcms#2169](https://github.com/Wilkes-Liberty/webcms/pull/2169)
drops the logout uid-cast patch because alpha11 already casts those account
ids. Host patches that do not touch the fingerprinted writers
(`openid_connect.install`, `src/Entity/OpenIDConnectClientEntity.php`) leave
these hashes unchanged.

## What the fingerprint binds

`BindingHistory::fingerprint()` fails closed unless:

- `Composer\InstalledVersions::getReference('drupal/openid_connect')` is exactly
  `3.0.0-alpha11` (Externalauth remains `2.0.15`)
- SHA-256 of the installed writer files matches `REVIEWED_WRITERS`
  (`openid_connect.install` and `src/Entity/OpenIDConnectClientEntity.php`)
- OpenID Connect schema is at least `30007` when the module is enabled
- The digest still includes that reviewed reference string, the writer-adjacent
  schema tuple, covered mappings, provider settings, and HMAC
  `chronicle-agency-history-key-v1`

The digest therefore changes if the reviewed reference string or writer bytes
change. Moving the pin from alpha9 to alpha11 changes the digest and requires
fresh qualification of already-qualified coverage.

## Method

Compared Drupal.org dist tarballs `openid_connect-3.0.0-alpha9` and
`openid_connect-3.0.0-alpha11` from
[ftp.drupal.org/files/projects](https://ftp.drupal.org/files/projects/).
Hashed the two fingerprinted writers on each release. Read the client-entity
authmap delete path, install/update hooks through `30007`, and
`LogoutService` account-id handling that hosts decorate with an int-typed
authmap.

## Observed alpha9 → alpha11 writer delta

| Area | Upstream change | Binding-writer effect |
| --- | --- | --- |
| `openid_connect.install` | Runtime `hook_requirements()` moves behind `LegacyRequirementsHook` into `OpenIDConnectRequirements` | Bytes change. Update hooks through `30007` remain; schema floor stays `30007`. Legacy `openid_connect_authmap` refusal is unchanged. |
| `OpenIDConnectClientEntity` | Adds `declare(strict_types=1)`, PHP attributes beside the D10 annotation, typed properties | Bytes change. `delete()` still calls `externalauth.authmap::deleteProvider()` for the client (same `open_connect.` provider-prefix typo as alpha9). |
| `LogoutService` (not fingerprinted) | Casts `currentUser->id()` to `int` before `AuthmapInterface::getAll()` | Hosts may drop the alpha9 logout-uid patch. Agency `OpenIdConnectLogoutUidTest` keeps proving logout against an int-typed authmap. |

### Writer hashes (SHA-256)

These match `BindingHistory::REVIEWED_WRITERS` on `3.0.0-alpha11`.

| File | SHA-256 |
| --- | --- |
| `openid_connect.install` | `f84dbf4d2ab892234e42e3f2061f90e2c0f2ef92acfca1228d4df47583a6c076` |
| `src/Entity/OpenIDConnectClientEntity.php` | `2639548f069323aeeb4a701fe2d2aba649cbebfeec54d2453505612ef6618d20` |

Previous alpha9 hashes (no longer reviewed):

| File | SHA-256 |
| --- | --- |
| `openid_connect.install` | `29c5cc805630aa882868cd9e0a284e8d391f0a4d81e33458f7973bc9e6a0bfb7` |
| `src/Entity/OpenIDConnectClientEntity.php` | `b856e68c823ed1ad248a4694ea0269f9993e5425df3e0268c6847629690cd532` |

## Decision recorded here

**2026-12-12 operator decision.** Move the reviewed reference from
`3.0.0-alpha9` to `3.0.0-alpha11`, refresh `REVIEWED_WRITERS` hashes, and
requalify. CI pin is `drupal/openid_connect:3.0.0-alpha11`. This package has
no Composer constraint that pins OpenID Connect; `fingerprint()` is the
authority. Already-qualified alpha9 coverage must be requalified against the
new digest.

`BindingHistoryFingerprintTest` pins the reviewed source string
`3.0.0-alpha11` and installed writer bytes (those assertions are not
skippable). `BindingFingerprintTest` proves a live alpha11 digest.
`BindingHistoryFingerprintDenyTest` continues to execute the fail-closed
throws for unreviewed Composer references and mismatched writer bytes.
