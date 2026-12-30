/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

// Package identity holds a gateway's identity: a random UUID it registers
// under and an RSA key pair.  Cacti seals device passwords to the public
// key with RSA-OAEP (SHA-1, as PHP's openssl_public_encrypt() with
// OPENSSL_PKCS1_OAEP_PADDING does), so only this gateway can read them.
package identity

import (
	"crypto"
	"crypto/rand"
	"crypto/rsa"
	"crypto/sha1" //nolint:gosec // OAEP with SHA-1 is what PHP's OpenSSL extension produces, and remains secure for OAEP
	"crypto/sha256"
	"crypto/x509"
	"encoding/base64"
	"encoding/pem"
	"errors"
	"fmt"
	"strings"
)

// SealedPrefix marks a password sealed by Cacti.
const SealedPrefix = "rsa-oaep:"

// Identity is a gateway's UUID and key pair.
type Identity struct {
	UUID string
	Key  *rsa.PrivateKey
}

// New generates an identity with a 3072 bit key.
func New() (*Identity, error) {
	key, err := rsa.GenerateKey(rand.Reader, 3072)
	if err != nil {
		return nil, err
	}

	id, err := NewUUID()
	if err != nil {
		return nil, err
	}

	return &Identity{UUID: id, Key: key}, nil
}

// NewUUID returns a random (version 4) UUID in lower case.
func NewUUID() (string, error) {
	b := make([]byte, 16)

	if _, err := rand.Read(b); err != nil {
		return "", err
	}

	b[6] = (b[6] & 0x0f) | 0x40
	b[8] = (b[8] & 0x3f) | 0x80

	return fmt.Sprintf("%x-%x-%x-%x-%x", b[0:4], b[4:6], b[6:8], b[8:10], b[10:16]), nil
}

// PrivatePEM encodes the private key to store it.
func (i *Identity) PrivatePEM() string {
	return string(pem.EncodeToMemory(&pem.Block{Type: "PRIVATE KEY", Bytes: mustPKCS8(i.Key)}))
}

func mustPKCS8(key *rsa.PrivateKey) []byte {
	b, err := x509.MarshalPKCS8PrivateKey(key)
	if err != nil {
		panic(err)
	}

	return b
}

// PublicPEM encodes the public key Cacti seals passwords to.
func (i *Identity) PublicPEM() string {
	b, err := x509.MarshalPKIXPublicKey(&i.Key.PublicKey)
	if err != nil {
		panic(err)
	}

	return string(pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: b}))
}

// Proof signs the UUID and the hash of the API Key, as Cacti keeps it, to
// prove to Cacti that this gateway holds the private key of its public key.
func (i *Identity) Proof(apiKey string) (string, error) {
	digest := sha256.Sum256(fmt.Appendf(nil, "%s\nsha256:%x", i.UUID, sha256.Sum256([]byte(apiKey))))

	signature, err := rsa.SignPKCS1v15(nil, i.Key, crypto.SHA256, digest[:])
	if err != nil {
		return "", err
	}

	return base64.StdEncoding.EncodeToString(signature), nil
}

// Load rebuilds an identity from a stored UUID and private key.
func Load(uuid, privatePEM string) (*Identity, error) {
	block, _ := pem.Decode([]byte(privatePEM))
	if block == nil {
		return nil, errors.New("the stored private key is not PEM")
	}

	parsed, err := x509.ParsePKCS8PrivateKey(block.Bytes)
	if err != nil {
		return nil, err
	}

	key, ok := parsed.(*rsa.PrivateKey)
	if !ok {
		return nil, errors.New("the stored private key is not RSA")
	}

	return &Identity{UUID: uuid, Key: key}, nil
}

// Open decrypts a password Cacti sealed to this gateway.  An empty value is
// no password.
func (i *Identity) Open(sealed string) (string, error) {
	if sealed == "" {
		return "", nil
	}

	if !strings.HasPrefix(sealed, SealedPrefix) {
		return "", errors.New("the password is not sealed to this gateway")
	}

	raw, err := base64.StdEncoding.DecodeString(strings.TrimPrefix(sealed, SealedPrefix))
	if err != nil {
		return "", err
	}

	plain, err := rsa.DecryptOAEP(sha1.New(), rand.Reader, i.Key, raw, nil) //nolint:gosec // see the package comment
	if err != nil {
		return "", errors.New("the password was sealed to another key; enter it again in Cacti")
	}

	return string(plain), nil
}

// Seal seals a password to the gateway's own key, as Cacti does, so a
// password Cacti sent readable is kept only sealed.
func (i *Identity) Seal(secret string) (string, error) {
	if secret == "" {
		return "", nil
	}

	return Seal(&i.Key.PublicKey, secret)
}

// Seal seals a password to a public key as Cacti does.
func Seal(pub *rsa.PublicKey, secret string) (string, error) {
	b, err := rsa.EncryptOAEP(sha1.New(), rand.Reader, pub, []byte(secret), nil) //nolint:gosec // see the package comment
	if err != nil {
		return "", err
	}

	return SealedPrefix + base64.StdEncoding.EncodeToString(b), nil
}
