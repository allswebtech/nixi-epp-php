<?php

declare(strict_types=1);

use AllsWeb\NixiEpp\Internal\Options;
use AllsWeb\NixiEpp\Internal\Session;
use AllsWeb\NixiEpp\Internal\Transport;
use AllsWeb\NixiEpp\NixiEppException;
use AllsWeb\NixiEpp\Tests\Support\Certs;
use AllsWeb\NixiEpp\Tests\Support\Registry;

/** The shared default fake registry (each test clears its directives first). */
function registry(): Registry
{
    static $r = null;
    if ($r === null) {
        $r = new Registry();
    }
    $r->steer([]);
    return $r;
}

test('tls: the context always verifies the server, with SNI, TLS 1.2+ and the client certificate', function () {
    $o = Options::from(['environment' => 'production', 'clientId' => 'example_in', 'password' => 'Secret-Pass1', 'certificate' => 'c.pem', 'privateKey' => 'k.pem']);
    $ssl = Session::sslOptions($o, '/ca.pem', '/c.pem', '/k.pem', '/empty-ca-dir');
    eq(true, $ssl['verify_peer']);
    eq(true, $ssl['verify_peer_name']);
    eq(false, $ssl['allow_self_signed']);
    eq(true, $ssl['SNI_enabled']);
    eq('epp.nixiregistry.in', $ssl['peer_name']);
    eq(STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT, $ssl['crypto_method']);
    // Bit 1 of every *_CLIENT constant only says "client"; the version bits must not include 1.0 or 1.1.
    eq(0, $ssl['crypto_method'] & ((STREAM_CRYPTO_METHOD_TLSv1_0_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT) & ~1), 'no TLS 1.0 / 1.1');
    eq('/ca.pem', $ssl['cafile']);
    eq('/empty-ca-dir', $ssl['capath'], 'capath is set, so php.ini openssl.capath adds no trust');
    eq('/c.pem', $ssl['local_cert']);
    eq('/k.pem', $ssl['local_pk']);
    ok(!array_key_exists('passphrase', $ssl));
    eq('epp.ote.nixiregistry.in', Options::from(['environment' => 'ote', 'clientId' => 'example_in', 'password' => 'Secret-Pass1', 'certificate' => 'c', 'privateKey' => 'k'])->host);
});

test('tls: mutual TLS with the fake registry: greeting, login, logout', function () {
    $reg = registry();
    $reg->clearLog();
    $c = $reg->client();
    $g = $c->connect();
    eq('nixi EPP Server - test', $g->serverId);
    ok($g->offers('urn:ietf:params:xml:ns:secDNS-1.1'));
    ok($c->isConnected());
    $c->close();
    eq(false, $c->isConnected());
    eq(['login', 'logout'], $reg->commands());
});

test('tls: a self-signed server certificate is refused (server_cert, not retryable)', function () {
    $reg = new Registry(['cert' => 'serverSelfSigned']);
    $e = throwsKind(fn () => $reg->client()->connect(), NixiEppException::SERVER_CERT, 'did not verify');
    eq(false, $e->retryable);
    eq([], $reg->commands(), 'the password never went out');
});

test('tls: a server certificate for another host name is refused', function () {
    $reg = new Registry(['cert' => 'serverWrongName']);
    throwsKind(fn () => $reg->client()->connect(), NixiEppException::SERVER_CERT);
    eq([], $reg->commands());
});

test('tls: verification uses the CA given, never another one', function () {
    $reg = registry();
    // The client CA did not sign the server certificate.
    throwsKind(fn () => $reg->client(['caFile' => Certs::path('clientCa')])->connect(), NixiEppException::SERVER_CERT);
});

test('tls: the registry refuses a client certificate it did not issue (client_cert)', function () {
    $reg = registry();
    $reg->clearLog();
    $e = throwsKind(fn () => $reg->client(['certificate' => Certs::path('rogueClient')])->connect(), NixiEppException::CLIENT_CERT);
    contains('refused this client certificate', $e->getMessage());
    eq(false, $e->retryable);
    eq([], $reg->commands());
});

test('tls: a TLS 1.2 only registry works', function () {
    $reg = new Registry(['tls12' => true]);
    $c = $reg->client();
    $c->connect();
    $c->close();
    eq(['login', 'logout'], $reg->commands());
});

test('tls: the full chain file and an encrypted key with its passphrase connect', function () {
    $reg = registry();
    $c = $reg->client(['certificate' => Certs::path('clientChain'), 'privateKey' => Certs::path('clientKeyEncrypted'), 'passphrase' => Certs::PASSPHRASE]);
    $c->connect();
    $c->close();
});

test('tls: PEM strings connect, and their temporary files are gone afterwards', function () {
    $reg = registry();
    $before = glob(sys_get_temp_dir() . '/nixiepp*') ?: [];
    $c = $reg->client(['certificate' => Certs::pem('client'), 'privateKey' => Certs::pem('clientKey'), 'caFile' => Certs::pem('serverCa')]);
    $c->connect();
    $c->close();
    eq($before, glob(sys_get_temp_dir() . '/nixiepp*') ?: []);
});

test('tls: a refused TCP connection is connect (retryable) and names the whitelist', function () {
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    ok($sock !== false);
    $name = (string) stream_socket_get_name($sock, false);
    fclose($sock);
    $port = (int) substr($name, strrpos($name, ':') + 1);
    $e = throwsKind(fn () => registry()->client(['port' => $port])->connect(), NixiEppException::CONNECT);
    eq(true, $e->retryable);
    contains('whitelisted', $e->getMessage());
});

test('tls: OpenSSL messages map to the right kinds', function () {
    eq(NixiEppException::SERVER_CERT, Transport::classify('error:0A000086:SSL routines::certificate verify failed', 'x'));
    eq(NixiEppException::SERVER_CERT, Transport::classify("Peer certificate CN=`wrong' did not match expected CN=`127.0.0.1'", 'x'));
    eq(NixiEppException::CLIENT_CERT, Transport::classify('error:0A000418:SSL routines::tlsv1 alert unknown ca', 'x'));
    eq(NixiEppException::CLIENT_CERT, Transport::classify('ssl3_read_bytes:sslv3 alert certificate expired', 'x'));
    eq(NixiEppException::CLIENT_CERT, Transport::classify('tlsv13 alert certificate required', 'x'));
    eq(NixiEppException::TIMEOUT, Transport::classify('Connection timed out', 'x'));
    eq(NixiEppException::CONNECT, Transport::classify('Connection refused', 'x'));
    eq(NixiEppException::CONNECT, Transport::classify('php_network_getaddresses: getaddrinfo failed', 'x'));
    eq(NixiEppException::TRANSPORT, Transport::classify('SSL: Connection reset by peer', 'x'));
});
