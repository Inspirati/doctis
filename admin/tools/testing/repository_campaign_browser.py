"""Temporary Firefox/Marionette inspection, without global browser settings."""
import base64
import json
import os
import shutil
import socket
import subprocess
import time
from pathlib import Path


class Browser:
    def __init__(self,c):
        assert shutil.which('firefox-esr'),'Firefox is unavailable'
        self.c=c;self.counter=0;self.profile=c.root/'firefox-profile';self.profile.mkdir(mode=0o700,exist_ok=True)
        with socket.socket() as sock:
            sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
        pac=self.profile/'proxy.pac'
        pac.write_text('function FindProxyForURL(url,host) { return host === '+json.dumps(c.client.host)+' ? "DIRECT" : "PROXY 127.0.0.1:1"; }')
        preferences={'marionette.port':port,'browser.shell.checkDefaultBrowser':False,'datareporting.policy.dataSubmissionEnabled':False,
            'toolkit.telemetry.enabled':False,'network.captive-portal-service.enabled':False,'network.proxy.type':2,
            'network.proxy.autoconfig_url':pac.as_uri(),'network.proxy.failover_direct':False,'network.proxy.no_proxies_on':''}
        (self.profile/'user.js').write_text(''.join('user_pref('+json.dumps(k)+', '+json.dumps(v)+');\n' for k,v in preferences.items()))
        self.log=(self.profile/'browser.log').open('ab')
        self.process=subprocess.Popen(['firefox-esr','--headless','--no-remote','--marionette','--profile',str(self.profile)],stdout=self.log,stderr=self.log)
        for _ in range(60):
            try:self.socket=socket.create_connection(('127.0.0.1',port),timeout=2);break
            except OSError:time.sleep(.2)
        else:raise AssertionError('Browser did not open its loopback control port')
        self.socket.settimeout(90);self.receive()
        self.capabilities=self.command('WebDriver:NewSession',{'capabilities':{'alwaysMatch':{'acceptInsecureCerts':False}}})

    def receive(self):
        length=b''
        while not length.endswith(b':'):
            value=self.socket.recv(1)
            if not value:raise AssertionError('Browser closed control connection')
            length+=value
        size=int(length[:-1]);data=b''
        while len(data)<size:data+=self.socket.recv(size-len(data))
        return json.loads(data)

    def command(self,name,args=None):
        self.counter+=1;msg=json.dumps([0,self.counter,name,args or {}]).encode()
        self.socket.sendall(str(len(msg)).encode()+b':'+msg)
        result=self.receive();assert result[2] is None,result[2]
        value=result[3]
        return value.get('value',value) if isinstance(value,dict) else value

    def js(self,script,*args):
        return self.command('WebDriver:ExecuteScript',{'script':script,'args':list(args),'newSandbox':False})

    def wait(self,script,timeout=30):
        limit=time.monotonic()+timeout
        while time.monotonic()<limit:
            if self.js('return '+script):return
            time.sleep(.25)
        raise AssertionError('Expected browser state did not appear')

    def navigate(self,path):
        from urllib.parse import urljoin
        url=urljoin(self.c.client.base,path);self.c.client.verify_url(url)
        self.command('WebDriver:Navigate',{'url':url})
        self.c.client.verify_url(self.js('return location.href'))

    def login(self):
        self.navigate('login_page.php')
        self.command('WebDriver:DeleteAllCookies')
        self.navigate('login_page.php')
        self.js('var f=document.querySelector("form[action*=login_password_page]"); if(new URL(f.action).origin!==location.origin) throw Error("Foreign action"); f.querySelector("[name=username]").value=arguments[0];f.submit();',self.c.credentials['username'])
        self.wait('!!document.querySelector("input[name=password]")')
        self.js('var f=document.querySelector("input[name=password]").form; if(new URL(f.action).origin!==location.origin) throw Error("Foreign action"); f.querySelector("[name=password]").value=arguments[0];f.submit();',self.c.credentials['password'])
        self.wait('!location.pathname.includes("login") && document.readyState==="complete"')
        self.c.client.verify_url(self.js('return location.href'))

    def screenshot(self,name):
        encoded=self.command('WebDriver:TakeScreenshot',{'id':None,'full':False,'hash':False})
        p=self.c.root/(name+'.png');p.write_bytes(base64.b64decode(encoded));p.chmod(0o600)
        return p

    def close(self):
        try:self.socket.close()
        finally:
            self.process.terminate()
            try:self.process.wait(timeout=10)
            except subprocess.TimeoutExpired:self.process.kill();self.process.wait()
            self.log.close()


class Chromium(Browser):
    """W3C WebDriver for an extracted, temporary Debian Chromium package."""
    def __init__(self,c,installation):
        import requests
        self.c=c;self.profile=c.root/'chromium-profile';self.profile.mkdir(mode=0o700,exist_ok=True)
        root=Path(installation)
        with socket.socket() as sock:
            sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
        self.base='http://127.0.0.1:'+str(port);self.http=requests.Session();self.http.trust_env=False
        self.log=(self.profile/'driver.log').open('ab')
        env=dict(os.environ,LD_LIBRARY_PATH=str(root/'usr/lib/x86_64-linux-gnu'),
                 XDG_CONFIG_HOME=str(self.profile/'config'),XDG_CACHE_HOME=str(self.profile/'cache'))
        self.process=subprocess.Popen([str(root/'usr/bin/chromedriver'),'--port='+str(port),'--allowed-ips=127.0.0.1'],stdout=self.log,stderr=self.log,env=env)
        for _ in range(60):
            try:
                if self.http.get(self.base+'/status',timeout=2).status_code==200:break
            except requests.RequestException:pass
            time.sleep(.2)
        args=['--headless=new','--no-sandbox','--no-first-run','--disable-default-apps','--disable-background-networking',
              '--user-data-dir='+str(self.profile/'data'),'--proxy-server=http://127.0.0.1:1','--proxy-bypass-list='+c.client.host]
        r=self.http.post(self.base+'/session',json={'capabilities':{'alwaysMatch':{'browserName':'chrome','goog:chromeOptions':{'binary':str(root/'usr/lib/chromium/chromium'),'args':args}}}},timeout=90)
        value=r.json()['value'];assert 'sessionId' in value,value
        self.session=value['sessionId'];self.capabilities=value['capabilities']

    def command(self,name,args=None):
        mapping={'WebDriver:SetWindowRect':('POST','/window/rect'),'WebDriver:Navigate':('POST','/url'),
            'WebDriver:ExecuteScript':('POST','/execute/sync'),'WebDriver:TakeScreenshot':('GET','/screenshot'),
            'WebDriver:PerformActions':('POST','/actions'),'WebDriver:DeleteAllCookies':('DELETE','/cookie')}
        method,path=mapping[name];payload=args or {}
        if name=='WebDriver:ExecuteScript':payload={k:payload[k] for k in ('script','args')}
        r=self.http.request(method,self.base+'/session/'+self.session+path,json=payload if method=='POST' else None,timeout=120)
        value=r.json()['value'];assert r.status_code==200,value
        return value

    def close(self):
        try:self.http.delete(self.base+'/session/'+self.session,timeout=15)
        finally:
            self.process.terminate()
            try:self.process.wait(timeout=10)
            except subprocess.TimeoutExpired:self.process.kill();self.process.wait()
            self.log.close()
