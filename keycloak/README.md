# Keycloak (local development)

The same realm as the Python version. `compose.yaml` runs Keycloak in dev mode on http://localhost:8080 (admin console: `admin` / `admin`) and imports `realm-gnango-dev.json` the first time it starts.

| Client | Type | Used by |
|---|---|---|
| `gnango-web` | public, authorization code + PKCE | web app on http://localhost:5173 |
| `gnango-mobile` | public, authorization code + PKCE | Expo app (`gnango://` and `exp://` redirects) |
| `gnango-dev` | public, password grant | `make token`, scripts and tests only; **never in a real realm** |

All three add the `gnango-api` audience that the services require (`JWT_AUDIENCE`).

**Test users** (password `gnango-dev`): `user-test@example.com` (create a shop to become its owner), `moussa@example.com` (invite them as a vendor). User ids are pinned in the realm file so shop memberships survive a re-import.

**Platform admin:** `admin@gnango.com` / `gnango-admin`, realm role `admin`: the only way to be an administrator (an `admin` role header without it is refused).

```
make token                                             # user-test@example.com
make token USER=admin@gnango.com PASSWORD=gnango-admin
```

**Login theme:** `themes/gnango` (mounted into the container) restyles Keycloak's pages.

**Changes to the realm file** are imported only on first start: remove the Keycloak container (`make down` then `make up`) to import it again.

**Google sign-in:** the `google` identity provider is imported disabled. Set `GOOGLE_CLIENT_ID` and `GOOGLE_CLIENT_SECRET` for the keycloak service (substituted at import, redirect URI `http://localhost:8080/realms/gnango/broker/google/endpoint`), then enable it in the admin console. It never creates an account: it links to the existing account with the same e-mail.

Tokens are issued for `http://localhost:8080/realms/gnango` (`JWT_ISSUER`). The services fetch the signing keys from inside the network (`JWKS_URL=http://keycloak:8080/...`), and Keycloak keeps the public issuer through `KC_HOSTNAME`.

The realm file is for local development only: test users, a password-grant client and `sslRequired: external`. A deployed realm has no test users nor `gnango-dev`, and its administrators use OTP/WebAuthn.
