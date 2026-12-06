#!/usr/bin/env python3
"""Real PHPMailer/SMTP over verified local TLS; no external mail is sent."""
import json
import os
import quopri
from pathlib import Path
import socket
import ssl
import subprocess
import tempfile
import threading

ROOT=Path(__file__).resolve().parents[1]

def openssl(*args):
    subprocess.run(['openssl',*args],check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)

def check(mode,root,ca,gift=False):
    capture=[];commands=[];ready=threading.Event();endpoint={};failure=[]
    def server():
        try:
            context=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER);context.load_cert_chain(root/'server.crt',root/'server.key')
            with socket.socket() as listener:
                listener.bind(('127.0.0.1',0));listener.listen(1);listener.settimeout(20);endpoint['port']=listener.getsockname()[1];ready.set()
                raw,_=listener.accept()
                try:
                    with (raw if mode=='starttls' else context.wrap_socket(raw,server_side=True)) as connection:
                        connection.settimeout(10);f=connection.makefile('rb');connection.sendall(b'220 localhost fixture\r\n');in_data=False;authenticating=False
                        while True:
                            line=f.readline()
                            if not line:break
                            if authenticating:
                                authenticating=False;connection.sendall(b'235 2.7.0 fixture authenticated\r\n');continue
                            if not in_data:commands.append(line.split(b' ',1)[0].decode().strip())
                            if in_data:
                                if line==b'.\r\n':
                                    in_data=False
                                    if mode=='uncertain':break
                                    connection.sendall(b'550 5.7.1 fixture rejected\r\n' if mode=='rejected' else b'250 2.0.0 queued as AZHMAIL123\r\n')
                                else:capture.append(line)
                            elif line.startswith(b'EHLO'):connection.sendall(b'250-localhost\r\n250-STARTTLS\r\n250 AUTH PLAIN\r\n' if mode=='starttls' else b'250-localhost\r\n250 AUTH PLAIN\r\n')
                            elif line.startswith(b'STARTTLS'):
                                connection.sendall(b'220 Ready for TLS\r\n');connection=context.wrap_socket(connection,server_side=True);f=connection.makefile('rb')
                            elif line.startswith(b'AUTH PLAIN'):connection.sendall(b'334 \r\n');authenticating=True
                            elif line.startswith((b'MAIL FROM:',b'RCPT TO:',b'RSET')):connection.sendall(b'250 2.1.0 ok\r\n')
                            elif line.startswith(b'DATA'):connection.sendall(b'354 end with dot\r\n');in_data=True
                            elif line.startswith(b'QUIT'):connection.sendall(b'221 goodbye\r\n');break
                            else:raise AssertionError('Unexpected SMTP command')
                except ssl.SSLError:
                    if mode!='untrusted':raise
        except BaseException as error:failure.append(error);ready.set()
    thread=threading.Thread(target=server,daemon=True);thread.start();assert ready.wait(5)
    php=root/'send.php';php.write_text('''<?php
require $argv[1].'/includes/bootstrap.php';
$cfg=['host'=>'localhost','port'=>(int)$argv[2],'username'=>'fixture','password'=>'fixture-password','fromEmail'=>'orders@example.invalid','fromName'=>'AZHottie','base'=>'https://store.example.invalid/studio'];
$row=['id'=>str_repeat('a',32),'subject'=>'Verified order update','detail'=>'<script>must remain text</script>','href'=>'shop-orders.php'];
// Production selects 465/587. This private protocol test uses a random local
// listener and the same implicit-TLS PHPMailer configuration.
$cfg['port']=$argv[3]==='starttls'?587:465;
$source=file_get_contents($argv[1].'/includes/shop-mail.php');
$source=str_replace("$".'mail->Port=(int)$'."cfg['port'];","$".'mail->Port=(int)$'."cfg['testPort'];",$source);
// Load only the transport into the test namespace to keep the real class and
// its certificate checks, with no production test-port setting.
$source=preg_replace('/<\\?php\\s*declare\\(strict_types=1\\);/','',$source,1);
$source=str_replace('az_shop_', 'protocol_shop_', $source);
$source=str_replace('final class AzShopSMTP', 'final class ProtocolSMTP', $source);
$source=str_replace('new AzShopSMTP()', 'new ProtocolSMTP()', $source);
eval($source);
$cfg['testPort']=(int)$argv[2];
if(($argv[4]??'')==='gift'){
    $job=['id'=>str_repeat('b',32),'mode'=>'live'];
    $target=['email'=>'recipient@example.invalid','href'=>'digital-card.php?delivery='.str_repeat('c',32),'optout'=>'digital-gift-optout.php?token='.str_repeat('d',32)];
    $message=az_gift_message($job,$target,$cfg);
    echo json_encode(protocol_shop_smtp_send($job['id'],$target['email'],$cfg,$message['subject'],$message['html'],$message['plain']));
}else echo json_encode(protocol_shop_mail_transport($row,['email'=>'buyer@example.invalid'],$cfg));
''')
    args=['php','-d','default_socket_timeout=4']
    if mode!='untrusted':args+=['-d','openssl.cafile='+str(ca)]
    result=subprocess.run(args+[str(php),str(ROOT),str(endpoint['port']),mode,'gift' if gift else 'order'],capture_output=True,text=True,timeout=30)
    thread.join(5);assert not thread.is_alive(),'SMTP fixture did not stop'
    if failure:raise failure[0]
    assert result.returncode==0,(result.stdout,result.stderr)
    data=json.loads(result.stdout);expected={'accepted':'accepted','starttls':'accepted','uncertain':'uncertain','rejected':'failed','untrusted':'failed'}[mode]
    assert data['status']==expected,(mode,data,commands,result.stderr)
    assert 'fixture-password' not in result.stdout+result.stderr
    if mode in ['accepted','starttls']:
        message=quopri.decodestring(b''.join(capture)).decode()
        assert '<azstudio-'+(('b' if gift else 'a')*32)+'@store.example.invalid>' in message
        if gift:
            assert 'recipient@example.invalid' in message and 'buyer@example.invalid' not in message
            assert 'https://store.example.invalid/studio/digital-card.php?delivery='+('c'*32) in message
            assert 'https://store.example.invalid/studio/digital-gift-optout.php?token='+('d'*32) in message
            assert 'View your order securely' not in message
        else:assert 'buyer@example.invalid' in message and '&lt;script&gt;' in message
    if mode=='untrusted':assert not capture,'Untrusted TLS must not transmit mail data'
    print('SMTP protocol '+('gift ' if gift else 'order ')+mode+': PASS',flush=True)

def run():
    with tempfile.TemporaryDirectory(prefix='azh-smtp-protocol-') as directory:
        root=Path(directory);ca=root/'ca.crt'
        openssl('req','-x509','-newkey','rsa:2048','-nodes','-keyout',str(root/'ca.key'),'-out',str(ca),'-subj','/CN=AZH SMTP Fixture CA','-days','1')
        openssl('req','-newkey','rsa:2048','-nodes','-keyout',str(root/'server.key'),'-out',str(root/'server.csr'),'-subj','/CN=localhost')
        (root/'extensions').write_text('subjectAltName=DNS:localhost\nextendedKeyUsage=serverAuth\n')
        openssl('x509','-req','-in',str(root/'server.csr'),'-CA',str(ca),'-CAkey',str(root/'ca.key'),'-CAcreateserial','-out',str(root/'server.crt'),'-days','1','-extfile',str(root/'extensions'))
        for gift in (False,True):
            for mode in ['accepted','starttls','uncertain','rejected','untrusted']:check(mode,root,ca,gift)

if __name__=='__main__':run()
