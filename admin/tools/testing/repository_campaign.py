#!/usr/bin/env python3
"""Remote repository campaign driver. Targets and credentials stay outside Git."""
import argparse
import base64
import contextlib
import hashlib
import json
import os
import re
import shlex
import subprocess
import time
from collections import Counter
from html.parser import HTMLParser
from pathlib import Path
from urllib.parse import urljoin, urlparse, parse_qs
import requests

REPO = Path(__file__).resolve().parents[3]


class Node:
    def __init__(self, tag='', attrs=None):
        self.tag, self.attrs, self.children = tag, dict(attrs or []), []

    @property
    def text(self):
        return ''.join(c.text if isinstance(c, Node) else c for c in self.children)

    def all(self, tag=None, **attrs):
        out = []
        for c in self.children:
            if isinstance(c, Node):
                if (tag is None or c.tag == tag) and all(c.attrs.get(k) == v for k, v in attrs.items()):
                    out.append(c)
                out.extend(c.all(tag, **attrs))
        return out


class Page(HTMLParser):
    VOID = {'input', 'br', 'meta', 'link', 'img', 'hr', 'source', 'area', 'wbr', 'embed'}

    def __init__(self, html):
        super().__init__(convert_charrefs=True)
        self.root = Node()
        self.stack = [self.root]
        self.feed(html)

    def handle_starttag(self, tag, attrs):
        node = Node(tag, attrs)
        self.stack[-1].children.append(node)
        if tag not in self.VOID:
            self.stack.append(node)

    def handle_endtag(self, tag):
        for i in range(len(self.stack)-1, 0, -1):
            if self.stack[i].tag == tag:
                self.stack = self.stack[:i]
                break

    def handle_data(self, data):
        self.stack[-1].children.append(data)

    def form(self, action=None, field=None):
        for f in self.root.all('form'):
            names = [n.attrs.get('name') for n in f.all('input')]
            if (action is None or action in f.attrs.get('action', '')) and (field is None or field in names):
                return f
        raise AssertionError('Expected application form is unavailable')

    def rows(self):
        return [[re.sub(r'\s+', ' ', n.text).strip() for n in row.children
                 if isinstance(n, Node) and n.tag in ('td', 'th')]
                for row in self.root.all('tr')]

    def mapping(self):
        return {r[0]:r[1] for r in self.rows() if len(r) == 2}


def fields(form):
    out = {}
    for n in form.all():
        name = n.attrs.get('name')
        if not name or 'disabled' in n.attrs:
            continue
        if n.tag == 'input':
            typ = n.attrs.get('type', 'text')
            if typ in ('submit', 'button', 'file') or (typ in ('checkbox','radio') and 'checked' not in n.attrs):
                continue
            out[name] = n.attrs.get('value', 'on' if typ == 'checkbox' else '')
        elif n.tag == 'textarea':
            out[name] = n.text
        elif n.tag == 'select':
            options = n.all('option')
            selected = [o for o in options if 'selected' in o.attrs] or options[:1]
            if selected:
                out[name] = selected[0].attrs.get('value', selected[0].text)
    return out


class Client:
    def __init__(self, base, allow_host, credentials, local_test=False):
        self.base, self.host = base.rstrip('/')+'/', allow_host
        self.local_test = local_test
        self.origin = urlparse(self.base)
        self.session = requests.Session()
        self.credentials = credentials
        self.verify_url(self.base)
        self.trace = []

    def verify_url(self, url):
        p = urlparse(url)
        local = self.local_test and p.hostname in ('127.0.0.1','localhost') and p.scheme == 'http'
        assert (p.scheme == 'https' or local) and p.hostname == self.host and p.port == self.origin.port, 'Target is outside the allowed development origin'
        assert not p.username and not p.password, 'Credentials must not be embedded in target URLs'

    def request(self, method, path, **kwargs):
        url = urljoin(self.base, path)
        if getattr(self, 'run', None):
            kwargs['headers'] = dict(kwargs.get('headers', {}), **{'X-Doctis-Test-Run':self.run})
        started = time.monotonic()
        for _ in range(15):
            self.verify_url(url)
            response = self.session.request(method, url, timeout=(20, 120), allow_redirects=False, **kwargs)
            self.trace.append({'method':method, 'path':urlparse(url).path, 'status':response.status_code,
                               'seconds':round(time.monotonic()-started, 3)})
            if not response.is_redirect:
                self.last_response = response
                return response
            url = urljoin(url, response.headers['Location'])
            if response.status_code == 303 or (response.status_code in (301,302) and method == 'POST'):
                method, kwargs = 'GET', {}
        raise AssertionError('Too many redirects')

    def page(self, path):
        r = self.request('GET', path)
        return self.healthy(r)

    def healthy(self, response):
        assert response.status_code == 200, 'Unexpected HTTP status '+str(response.status_code)
        assert not re.search(r'(?:Fatal error:|APPLICATION ERROR #|<b>Warning</b>:|<b>Deprecated</b>:)', response.text, re.I), 'Application diagnostic in response'
        assert not re.search(r'/login(?:_password)?_page\.php', response.url), 'Authentication expired'
        return Page(response.text)

    def login(self, username=None, password=None):
        self.__dict__.pop('restore_form',None)
        username = username or self.credentials['username']
        password = self.credentials['password'] if password is None else password
        self.request('GET', 'login_page.php')
        r = self.request('POST', 'login_password_page.php', data={'username':username,'return':'my_view_dwg_page.php'})
        f = Page(r.text).form('login.php')
        d = fields(f)
        d['password'] = password
        r = self.request('POST', f.attrs['action'], data=d)
        self.healthy(r)
        return r

    def submit(self, form, data=None, page_url='', files=None, healthy=True):
        d = fields(form)
        d.update(data or {})
        r = self.request('POST', form.attrs.get('action') or page_url, data=d, files=files)
        if healthy:
            self.healthy(r)
        return r

    def helper(self, action, **payload):
        p = self.page('manage_repository_test_page.php')
        f = p.form(field='repository_testing_token')
        payload.setdefault('run',getattr(self,'run',''))
        r = self.submit(f,{'action':action,'payload':json.dumps(payload)},'manage_repository_test_page.php',healthy=False)
        data = r.json()
        assert r.status_code == 200 and 'result' in data, 'Test helper rejected operation: '+str(data.get('error'))
        return data['result']


class Campaign:
    def __init__(self, args):
        self.args = args
        self.root = Path(args.evidence).resolve()
        self.root.mkdir(parents=True, exist_ok=True, mode=0o700)
        self.results_path = self.root/'results.json'
        self.state_path = self.root/'manifest.json'
        self.results = json.loads(self.results_path.read_text())
        self.state = json.loads(self.state_path.read_text()) if self.state_path.exists() else {'prefix':'RT'+os.urandom(3).hex(), 'projects':{}, 'repositories':{}, 'documents':{}}
        vals = {}
        for line in Path(args.credentials).expanduser().read_text().splitlines():
            if '=' in line and not line.startswith('#'):
                k,v = line.split('=',1)
                vals[k] = shlex.split(v)[0] if v else ''
        self.credentials = {'username':vals.get('DOCTIS_TEST_USER',vals.get('DOCTIS_LIVE_USER')),
                            'password':vals.get('DOCTIS_TEST_PASSWORD',vals.get('DOCTIS_LIVE_PASSWORD'))}
        self.client = Client(args.base_url,args.allow_host,self.credentials,local_test=getattr(args,'local_test',False))
        self.current = None

    def save(self):
        for p,data in [(self.results_path,self.results),(self.state_path,self.state)]:
            temporary=p.with_suffix(p.suffix+'.tmp')
            temporary.write_text(json.dumps(data,indent=2,ensure_ascii=False));temporary.chmod(0o600);temporary.replace(p)
        self.report()

    def report(self):
        counts = Counter(c['status'] for c in self.results['cases'].values())
        status = self.results.get('execution_status','In progress')
        text = '# Project repository association and submodule test results\n\nUpdated: '+time.strftime('%d %B %Y')+'. Status: '+status+'.\n\n'
        text += 'Campaign: [test plan](PROJECT_REPOSITORY_TEST_PLAN.md). Expected starting application commit: `1e629bda6`'
        text += '; verified remotely.\n\n' if self.results['cases']['PRE-01']['status'] == 'Pass' else '; not reverified remotely during this campaign.\n\n'
        text += 'Actual remote development results are recorded below. Private manifests,\naccount details, deployment URLs, runtime IDs and raw traces stay outside Git.\n\n'
        text += '## Progress\n\n'+', '.join(f'{k}: **{v}**' for k,v in sorted(counts.items()))+'.\n\n'
        if counts.get('Fail') or counts.get('Blocked'):
            text += 'Campaign acceptance remains incomplete while failed or required blocked cases\nremain. Execution results below distinguish the UI finding, independent operator\nacceptance and documented storage/LFS boundaries.\n\n'
        deployed = self.state.get('deployed_commit')
        runtime = self.state.get('final_snapshot',self.state.get('snapshot_before',{}))
        if deployed:
            text += 'Campaign support deployed at `'+deployed+'`; application PHP '+str(runtime.get('php','not recorded'))+' / '+str(runtime.get('git','Git version not recorded'))+'.\n\n'
        workloads = self.root/'scale-workloads.json'
        if workloads.exists():
            text += '## Measured performance\n\nTimes are end-to-end seconds over the remote connection, with 20 samples per\noperation/workload, sample medians and nearest-rank p95 values. Fixture creation\nand transfers are excluded. Background projects/stores include the earlier\ncampaign cases.\n\n'
            text += '| Generated projects/stores | Total projects/stores | Preview median / p95 | Retry median / p95 |\n| --- | --- | --- | --- |\n'
            for w in json.loads(workloads.read_text()):
                text += f'| {w["fixture_projects"]}/{w["fixture_repositories"]} | {w["total_projects"]}/{w["total_repositories"]} | {w["preview_median"]:.3f} / {w["preview_p95"]:.3f} | {w["retry_median"]:.3f} / {w["retry_p95"]:.3f} |\n'
            text += '\nThe plan\'s provisional p95 investigation thresholds are preview 5/15 seconds\nand Retry 30/60 seconds for the smaller/larger workloads. Git process counts\nare unavailable through HTTP; complete ref/audit snapshots detect unwanted\nno-change growth. These measurements do not establish a production capacity limit.\n\n'
        load = self.root/'concurrent-reader-writer-load.json'
        if load.exists():
            text += 'Concurrent browse/download timings below cover one request pair per reader,\nwhile separate sessions push, upload and preview. The small sample counts\nmake these a correctness/load smoke test rather than a capacity benchmark.\n\n'
            text += '| Readers | Samples | Read pair median / p95 (seconds) |\n| --- | --- | --- |\n'
            for readers,w in json.loads(load.read_text()).items():
                text += f'| {readers} | {len(w["durations"])} | {w["median"]:.3f} / {w["p95"]:.3f} |\n'
            text += '\n'
        browsers = self.root/'browser-layout.json'
        if browsers.exists():
            versions=[]
            for name,details in json.loads(browsers.read_text()).items():
                caps=details['capabilities'];caps=caps.get('capabilities',caps)
                versions.append(name+' '+caps.get('browserVersion','version not recorded'))
            text += 'Browser checks: '+', '.join(versions)+' on Linux at widths\n1600, 1024 and 640 pixels. Table scrolling, visible controls and keyboard\nTab navigation were exercised in both. UI-01 below records the inherited\nnarrow-screen overflow. Hindi visual inspection used a temporary client font\nbecause the minimal VM lacked Devanagari glyphs; no server or OS font setting\nwas changed. Private screenshots include the client-font gap and the legible\nHindi rendering.\n\n'
        if self.results.get('local_verification'):
            local = self.results['local_verification']
            text += '## Supplemental local verification\n\n'
            text += 'These checks used PHP 8.4, a disposable database, separate temporary Git/LFS\nroots and disabled email. They do not establish remote Docker/PHP behaviour\nand do not count as passes in the remote case matrix.\n\n'
            text += '| Check | Result |\n| --- | --- |\n'
            text += f'| Core suite, including bounded-helper cases | {local["tests"]} tests / {local["assertions"]} assertions; one existing skip |\n'
            text += '| First working path | Passed project/store creation, child gateway push, first parent composition, recursive checkout, parent upload/download, pinned retry, explicit refresh, old-baseline checkout and no-change idempotence |\n'
            text += '| Helper HTTP guards | Four passed: anonymous denial, missing CSRF rejection, mutation outside the fixture refused, developer denied |\n'
            text += '| Driver origin guards | Passed restricted-origin recursive checkout and URL/redirect rejection; mock foreign redirects were rejected before any follow-up request |\n\n'
            text += 'Harness errors were corrected and affected cases repeated. Prior attempts remain\nin private evidence; a final pass describes the corrected execution.\n\n'
            text += 'Private evidence includes the core logs, synthetic manifest, Git clones and\n`local-verification-final.json` (earlier rehearsal results are retained). Local\nevidence remains separate from the remote cases.\n\n'
            if self.results.get('local_cleanup'):
                text += self.results['local_cleanup']+'\n\n'
        text += '## Defects and limitations\n\n'
        text += '\n'.join('- '+d for d in self.results['defects']) if self.results['defects'] else 'No confirmed defects recorded yet.'
        cleanup = [event['result'] for event in self.results.get('events',[]) if event.get('event')=='remote-cleanup']
        if cleanup:
            text += '\n\n## Final development state\n\n'+cleanup[-1]+'\n\nSynthetic demonstration fixtures remain available. Their actual links and clone\ncommands are in the private `DEMONSTRATION.md`; use a fresh personal API token.\nThe forced-deletion negative fixture is intentionally unusable and is excluded\nfrom that demonstration. No live-server request or global service-configuration\nchange was part of this campaign.'
        text += '\n\n## Case results\n\n| Case | Status | Result and evidence |\n| --- | --- | --- |\n'
        for key,c in self.results['cases'].items():
            notes = '; '.join(c['observations']) or 'Pending campaign execution.'
            text += f'| {key} | {c["status"]} | {notes.replace("|","/").replace(chr(10)," ")} |\n'
        destination = self.root/'local-report.md' if getattr(self.args,'local_test',False) else REPO/'doc/git/PROJECT_REPOSITORY_TEST_RESULTS.md'
        destination.write_text(text)

    @contextlib.contextmanager
    def case(self, key):
        self.current = key
        c = self.results['cases'][key]
        if c['status'] in ('Fail','Pass','Blocked'):
            c.setdefault('attempts',[]).append({k:v for k,v in c.items() if k!='attempts'})
        started = time.monotonic()
        c.pop('error',None)
        c.update(status='Running', observations=[], assertions=[],commit=self.state.get('deployed_commit'),started=time.time())
        self.save()
        try:
            yield
        except Exception as exc:
            c['status'] = 'Fail'
            c['observations'].append('Execution stopped; private trace contains the failing step.')
            c['error'] = repr(exc)
            raise
        else:
            c['status'] = 'Pass'
        finally:
            c['seconds'] = round(time.monotonic()-started,3)
            self.current = None
            self.save()

    def check(self, ok, label):
        assert ok,label
        self.results['cases'][self.current]['assertions'].append(label)

    def note(self, message):
        self.results['cases'][self.current]['observations'].append(message)

    def git(self, *args, check=True, auth=True):
        env = os.environ.copy()
        env.update(GIT_AUTHOR_NAME='Repository campaign',GIT_COMMITTER_NAME='Repository campaign',
                   GIT_AUTHOR_EMAIL='repository-test@example.invalid',GIT_COMMITTER_EMAIL='repository-test@example.invalid',GIT_TERMINAL_PROMPT='0',
                   GIT_CONFIG_GLOBAL=os.devnull,GIT_CONFIG_NOSYSTEM='1',GIT_LFS_SKIP_SMUDGE='1')
        origin = self.client.origin._replace(path='/',params='',query='',fragment='').geturl()
        settings = [('http.followRedirects','false'), ('credential.helper',''),
                    ('protocol.allow','never'), ('protocol.https.allow','always'),
                    ('http.proxy','http://127.0.0.1:1'), ('http.'+origin+'.proxy','')]
        if getattr(self.args,'local_test',False):
            settings.append(('protocol.http.allow','always'))
        if auth and self.state.get('token'):
            encoded = base64.b64encode((self.credentials['username']+':'+self.state['token']).encode()).decode()
            settings.append(('http.'+origin+'.extraHeader','Authorization: Basic '+encoded))
        if self.state.get('run'):
            settings.append(('http.'+origin+'.extraHeader','X-Doctis-Test-Run: '+self.state['run']))
        env['GIT_CONFIG_COUNT'] = str(len(settings))
        for index,(key,value) in enumerate(settings):
            env['GIT_CONFIG_KEY_'+str(index)] = key
            env['GIT_CONFIG_VALUE_'+str(index)] = value
        for a in map(str,args):
            if a.startswith(('http://','https://')):
                self.client.verify_url(a)
        p = subprocess.run(['git',*map(str,args)],env=env,text=True,capture_output=True,timeout=120)
        if check and p.returncode:
            raise AssertionError('Git command failed: '+p.stderr)
        return p

    def project(self, alias, parent=None):
        if alias in self.state['projects']:
            return self.state['projects'][alias]
        name = self.state['prefix']+'-'+alias
        p = self.client.page('manage_proj_page.php')
        existing = next((a.attrs['href'] for a in p.root.all('a') if a.text.strip().endswith(name) and 'manage_proj_edit_page.php?' in a.attrs.get('href','')),None)
        if existing:
            pid = int(parse_qs(urlparse(existing).query)['project_id'][0])
            self.state['projects'][alias] = pid;self.save()
            if getattr(self.client,'run',None):self.client.helper('register',projects=[pid])
            return pid
        path = 'manage_proj_create_page.php'
        if parent is not None:
            path += '?parent_id='+str(parent)
        p = self.client.page(path)
        f = p.form('manage_proj_create.php')
        d = {'name':name,'description':'Synthetic repository campaign fixture','status':'10','view_state':'10', 'inherit_global':'on'}
        if parent is not None:
            d.update(parent_id=str(parent),inherit_parent='on')
        self.client.submit(f,d)
        p = self.client.page('manage_proj_page.php')
        link = next(a.attrs['href'] for a in p.root.all('a') if a.text.strip().endswith(name) and 'manage_proj_edit_page.php?' in a.attrs.get('href',''))
        pid = int(parse_qs(urlparse(link).query)['project_id'][0])
        self.state['projects'][alias] = pid
        self.save()
        if getattr(self.client,'run',None):
            self.client.helper('register',projects=[pid])
        return pid

    def repoform(self, project):
        return self.client.page('manage_proj_edit_page.php?project_id='+str(project)).form('manage_proj_repo_update.php')

    def confirmed(self, response):
        p = Page(response.text)
        try:
            f = p.form(field='_confirmed')
        except AssertionError:
            f = next((f for f in p.root.all('form') if 'confirm_token' in fields(f)),None)
            if f is None:
                return response
        return self.client.submit(f,page_url=response.url)

    def own_store(self, alias, project, policy='document'):
        if alias in self.state['repositories']:
            return self.state['repositories'][alias]
        f = self.repoform(project)
        r = self.client.submit(f,{'action':'create'})
        self.confirmed(r)
        p = self.client.page('manage_proj_edit_page.php?project_id='+str(project))
        link = next(a.attrs['href'] for a in p.root.all('a') if 'manage_git_store_page.php?repo=' in a.attrs.get('href',''))
        basename = parse_qs(urlparse(link).query)['repo'][0]
        rid = int(re.search(r'-r(\d+)$',basename)[1])
        url = urljoin(self.client.base,'/git/'+basename+'.git')
        self.state['repositories'][alias]={'id':rid,'basename':basename,'url':url,'owner':project}
        self.save()
        if policy=='source':
            self.client.submit(self.repoform(project),{'action':'update','push_policy':'source','source_release_enabled':'on'})
        return self.state['repositories'][alias]

    def link(self, child, parent):
        p = self.client.page('manage_proj_edit_page.php?project_id='+str(parent))
        for a in p.root.all('a'):
            href=a.attrs.get('href','')
            if 'manage_proj_subproj_delete.php?' in href and parse_qs(urlparse(href).query).get('subproject_id')==[str(child)]:
                return self.client.last_response
        f = p.form('manage_proj_subproj_add.php')
        return self.client.submit(f,{'project_id':parent,'subproject_id':child,'inherit_parent':'on'})

    def unlink(self, child, parent):
        p = self.client.page('manage_proj_edit_page.php?project_id='+str(parent))
        link = next((a.attrs['href'] for a in p.root.all('a') if 'manage_proj_subproj_delete.php?' in a.attrs.get('href','')
                     and parse_qs(urlparse(a.attrs['href']).query).get('subproject_id')==[str(child)]),None)
        if link is None:return self.client.last_response
        r=self.client.request('GET',link);self.client.healthy(r)
        return r

    def assign(self, project, repository):
        r = self.client.submit(self.repoform(project),{'action':'assign','repository_id':repository})
        return self.confirmed(r)

    def composition(self, project, action=None):
        url = 'manage_repo_submodules_page.php?project_id='+str(project)
        p = self.client.page(url)
        if action:
            p = self.client.healthy(self.client.submit(p.form(field='fingerprint'),{'action':action}))
        entries = [row for row in p.rows() if len(row)==4 and re.fullmatch('[a-f0-9]{40}',row[2])]
        return {'entries':entries,'blocked':'Composition blocked' in p.root.text,'text':p.root.text}

    def token(self):
        if self.state.get('token'):
            return self.state['token']
        p = self.client.page('api_tokens_page.php')
        r = self.client.submit(p.form('api_token_create.php'),{'token_name':self.state['prefix']+'-campaign'})
        token = next(n.text.strip() for n in Page(r.text).root.all('div') if n.attrs.get('class')=='well')
        self.state['token']=token;self.save()
        return token

    def clone(self, alias, repository, recursive=False):
        path = self.root/alias
        if not path.exists():
            self.git('clone',repository['url'],path)
        if recursive:
            self.init_submodules(path)
        return path

    def init_submodules(self, path):
        """Validate each recorded URL before Git can contact a child origin."""
        path = Path(path).resolve()
        modules = path/'.gitmodules'
        if not modules.exists():
            return
        assert not modules.is_symlink() and modules.is_file(), 'Unexpected .gitmodules type'
        result = self.git('config','--file',modules,'--get-regexp',r'^submodule\..*\.(url|path)$',check=False)
        assert result.returncode in (0,1), 'Cannot parse .gitmodules'
        entries = {}
        for line in result.stdout.splitlines():
            key,value = line.split(None,1)
            section,field = key.rsplit('.',1)
            assert field not in entries.setdefault(section,{}), 'Duplicate module field'
            entries[section][field] = value
        remote = self.git('-C',path,'remote','get-url','origin').stdout.strip()
        self.client.verify_url(remote)
        for entry in entries.values():
            url = entry['url']
            if url.startswith(('./','../')):
                url = urljoin(remote+'/',url)
            self.client.verify_url(url)
            child = (path/entry['path']).resolve()
            assert child != path and path in child.parents, 'Unsafe module checkout path'
        for entry in entries.values():
            self.git('-C',path,'submodule','update','--init','--',entry['path'])
            self.init_submodules(path/entry['path'])

    def commit(self, path, filename, data, message='Synthetic content'):
        target=Path(path)/filename;target.parent.mkdir(parents=True,exist_ok=True)
        target.write_bytes(data if isinstance(data,bytes) else data.encode())
        self.git('-C',path,'add','--',filename)
        self.git('-C',path,'commit','-qm',message)
        self.git('-C',path,'push','origin','HEAD')
        return self.git('-C',path,'rev-parse','HEAD').stdout.strip()

    def document(self, alias, project, filename=None, content=None):
        if alias in self.state['documents']:
            return self.state['documents'][alias]
        self.client.request('GET','set_project.php',params={'project_id':project,'ref':'dwg_create_page.php'})
        p = self.client.page('dwg_create_page.php?project_id='+str(project))
        f = p.form('dwg_create.php')
        d = {'dwg_title':self.state['prefix']+'-'+alias,'description':'Synthetic fixture','project_id':project,'dwg_entry_stay':'0'}
        files = {'primary_document_file':(filename,content,'text/plain')} if filename else None
        r = self.client.submit(f,d,files=files)
        links = [a.attrs['href'] for a in Page(r.text).root.all('a') if re.search(r'dwg_view\.php\?id=\d+',a.attrs.get('href',''))]
        match = re.search(r'dwg_view\.php\?id=(\d+)',r.url)
        did = int(match[1]) if match else int(re.search(r'id=(\d+)',links[0])[1])
        self.state['documents'][alias]=did;self.save()
        return did

    def upload(self, document, filename, content, healthy=True):
        p = self.client.page('dwg_view.php?id='+str(document))
        f = p.form('dwg_primary_file_update.php')
        return self.client.submit(f,files={'primary_document_file':(filename,content,'text/plain')},healthy=healthy)

    def download(self, document):
        p = self.client.page('dwg_view.php?id='+str(document))
        links = [a.attrs['href'] for a in p.root.all('a') if 'file_download.php?' in a.attrs.get('href','') and 'type=dwg_primary&' in a.attrs['href']]
        assert links,'Primary download link missing'
        r = self.client.request('GET',links[0]);assert r.status_code==200
        return r.content


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--base-url',required=True)
    parser.add_argument('--allow-host',required=True)
    parser.add_argument('--credentials',required=True)
    parser.add_argument('--evidence',required=True)
    parser.add_argument('--repeat-case',action='append',default=[])
    parser.add_argument('--only-case',action='append',default=[])
    parser.add_argument('phase',choices=['preflight','baseline','smoke','association','composition','versions','security','failures','integration','recovery','scale','finish'])
    args = parser.parse_args()
    campaign = Campaign(args)
    try:
        campaign.client.login()
        if args.phase == 'preflight':
            with campaign.case('PRE-01'):
                p = campaign.client.page('manage_git_checkout_page.php')
                state = p.mapping()
                campaign.state['checkout_before'] = state
                campaign.check(state.get('Commit','').startswith('1e629bda6'),'Deployed implementation baseline matches')
                campaign.check(state.get('Content changes')=='0','Application checkout has no modified source content')
                campaign.note('Verified deployed implementation baseline and same-origin development-only requests.')
            p = campaign.client.page('manage_repo_associations_page.php')
            campaign.state['association_before'] = p.rows()
            campaign.state['project_ids_before'] = [int(parse_qs(urlparse(a.attrs['href']).query)['project_id'][0])
                for a in p.root.all('a') if 'manage_proj_edit_page.php?project_id=' in a.attrs.get('href','') and '#repository' in a.attrs['href']]
            p = campaign.client.request('GET','manage_php_error_log_page.php?count=2000')
            campaign.state['php_log_before'] = [n.text for n in Page(p.text).root.all('pre')]
            campaign.save()
        else:
            from repository_campaign_cases import run
            run(campaign,args.phase)
        print(json.dumps({'phase':args.phase,'counts':dict(Counter(c['status'] for c in campaign.results['cases'].values()))}))
    finally:
        campaign.save()
        p = campaign.root/'http-trace.json'
        existing = json.loads(p.read_text()) if p.exists() else []
        p.write_text(json.dumps(existing+campaign.client.trace,indent=2));p.chmod(0o600)


if __name__ == '__main__':
    main()
