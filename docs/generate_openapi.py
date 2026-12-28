import json
from pathlib import Path
spec={'openapi':'3.0.3','info':{'title':'Runia Control','version':'1.9.0','description':'Administración privada y licenciamiento centralizado. El propietario usa una sesión HttpOnly con CSRF; los productos usan credenciales de instalación independientes. En Swagger las cookies se gestionan automáticamente.'},'servers':[{'url':'/api/v1'}],'components':{'securitySchemes':{'OwnerSession':{'type':'apiKey','in':'cookie','name':'runia_control_session','description':'Cookie HttpOnly emitida por Laravel; el navegador la envía automáticamente. Las escrituras requieren X-XSRF-TOKEN.'},'InstallationToken':{'type':'http','scheme':'bearer'}}},'paths':{}}
S=lambda **kw: {'type':'string',**kw}
U={'type':'string','format':'uuid'}
D={'type':'string','format':'date-time'}
I=lambda mn=0: {'type':'integer','minimum':mn}
E=lambda *items: S(enum=list(items))
O=lambda properties, required=(): {'type':'object','properties':properties,**({'required':list(required)} if required else {})}
status=E('active','archived')
def op(path, method, tag, summary, props=None, required=(), auth='OwnerSession', code='200', example=None):
    item={'tags':[tag],'summary':summary,'security':[{auth:[]}] if auth else [],'responses':{code:{'description':'Operación correcta'},'401':{'description':'No autenticado'},'403':{'description':'No autorizado'},'404':{'description':'No encontrado'},'409':{'description':'Conflicto de estado o duplicado'},'422':{'description':'Datos inválidos'},'419':{'description':'CSRF o sesión inválidos'},'429':{'description':'Límite de solicitudes'}}}
    import re
    for name in re.findall(r'\{(\w+)\}',path): item.setdefault('parameters',[]).append({'name':name,'in':'path','required':True,'schema':S() if '/audit/' in path else U})
    if props is not None:
        schema=O(props,required); media={'schema':schema};
        if example is not None: media['example']=example
        item['requestBody']={'required':True,'content':{'application/json':media}}
    if method=='get' and not path.endswith('}') and tag in ['Clientes','Productos','Funcionalidades','Planes','Licencias','Instalaciones','Cobros','Versiones','Auditoría']:
        item.setdefault('parameters',[]).extend([{'name':'page','in':'query','schema':I(1)},{'name':'per_page','in':'query','schema':{'type':'integer','minimum':1,'maximum':100}}])
    if code!='204': item['responses'][code]['content']={'application/json':{'schema':{'type':'object','additionalProperties':True}}}
    spec['paths'].setdefault(path,{})[method]=item
op('/admin/login','post','Acceso','Iniciar sesión del propietario (CSRF requerido)',{'email':S(format='email'),'password':S(format='password'),'code':S(description='TOTP o código de recuperación',nullable=True)},['email','password'],None)
op('/admin/me','get','Acceso','Consultar propietario')
op('/admin/logout','post','Acceso','Cerrar sesión del propietario',code='204')
op('/admin/dashboard','get','Resumen','Consultar indicadores')
resources={
 'customers':('Clientes',{'name':S(),'email':S(format='email',nullable=True),'tax_id':S(nullable=True),'status':E('active','suspended')},['name'],['name','email','tax_id','status']),
 'products':('Productos',{'code':S(),'name':S(),'description':S(nullable=True),'status':status},['code','name'],['name','description','status']),
 'features':('Funcionalidades',{'product_id':U,'code':S(),'name':S(),'kind':E('boolean','limit')},['product_id','code','name','kind'],[]),
 'plans':('Planes',{'product_id':U,'code':S(),'name':S(),'deployment':E('local','cloud'),'status':status},['product_id','code','name','deployment'],['name','status']),
 'plan-versions':('Planes',None,[],[]), 'licenses':('Licencias',None,[],[]), 'installations':('Instalaciones',None,[],[]), 'subscriptions':('Cobros',None,[],[]),
 'payments':('Cobros',{'license_id':U,'amount_minor':I(),'currency':S(example='PEN'),'reference':S(),'paid_at':D},['license_id','amount_minor','currency','reference','paid_at'],[]),
 'releases':('Versiones',{'product_id':U,'version':S(),'notes':S(nullable=True),'sha256':S(nullable=True)},['product_id','version'],[]),
 'audit':('Auditoría',None,[],[])}
for k,(tag,props,required,updates) in resources.items():
    path='/admin/'+k; op(path,'get',tag,'Listar '+k); op(path+'/{id}','get',tag,'Consultar '+k)
    if props: op(path,'post',tag,'Crear '+k,props,required,code='201')
    if updates: op(path+'/{id}','patch',tag,'Editar '+k,{k:props[k] for k in updates})
op('/admin/plans/{plan}/versions','post','Planes','Publicar versión inmutable',{'price_minor':I(),'currency':S(example='PEN'),'billing_cycle':E('once','monthly','yearly','trial'),'max_installations':I(1),'entitlements':{'type':'object','additionalProperties':{'oneOf':[{'type':'boolean'},I()]}}},['price_minor','currency','billing_cycle','max_installations','entitlements'],code='201',example={'price_minor':150000,'currency':'PEN','billing_cycle':'once','max_installations':1,'entitlements':{'pos':True,'terminals':5}})
op('/admin/licenses','post','Licencias','Emitir licencia manual sin cobro (cortesía o prueba)',{'customer_id':U,'plan_version_id':U,'starts_at':D,'expires_at':{**D,'nullable':True}},['customer_id','plan_version_id'],code='201')
op('/admin/licenses/{id}/status','patch','Licencias','Suspender, reactivar o revocar',{'status':E('active','suspended','revoked')},['status'])
op('/admin/licenses/{id}/renew','post','Licencias','Extender vencimiento',{'expires_at':D},['expires_at'])
op('/admin/licenses/{id}/change-plan','post','Licencias','Cambiar versión de plan del mismo producto, modalidad, moneda y ciclo (sin cobro automático)',{'plan_version_id':U},['plan_version_id'])
op('/admin/licenses/{id}/rotate-key','post','Licencias','Rotar clave de activación (requiere contraseña; no revoca instalaciones existentes)',{'password':S(format='password')},['password'])
op('/admin/installations/{id}/revoke','post','Instalaciones','Revocar instalación',code='204')
op('/licensing/activate','post','API de productos','Activar instalación',{'activation_key':S(description='Local: runia_lic_ + 64 hex. Cloud: runia_cloud_ + 64 hex, de un solo uso, vinculado a identidad y clave pública.'),'product':S(),'client_id':U,'deployment':E('local','cloud'),'public_key':S(minLength=43,maxLength=43),'label':S(),'timestamp':I(),'nonce':U,'signature':S(minLength=86,maxLength=86)},['activation_key','product','client_id','deployment','public_key','timestamp','nonce','signature'],None,code='201')
op('/licensing/validate','post','API de productos','Renovar autorización firmada',{'product':S(),'client_id':U,'deployment':E('local','cloud'),'installation_id':U,'timestamp':I(),'nonce':U,'signature':S(minLength=86,maxLength=86)},['product','client_id','deployment','installation_id','timestamp','nonce','signature'],'InstallationToken')
for path,method,code,props in [
('/admin/login','post','200',{'user':O({'id':I(1),'name':S(),'email':S(format='email')}),'session':O({'idle_timeout_minutes':I(1),'absolute_timeout_seconds':I(1)})}),
('/admin/me','get','200',{'user':O({'id':I(1),'name':S(),'email':S(format='email')})}),
('/admin/licenses','post','201',{'license':{'type':'object','additionalProperties':True},'activation_key':S()}),
('/licensing/activate','post','201',{'license_id':U,'installation_id':U,'installation_credential':S(),'lease':S(),'expires_at':D,'token_type':S(example='EdDSA')}),
('/licensing/validate','post','200',{'lease':S(),'expires_at':D,'token_type':S(example='EdDSA')})]:
    spec['paths'][path][method]['responses'][code]['content']['application/json']['schema']=O(props)
spec['paths']['/sanctum/csrf-cookie'] = {'get': {'servers':[{'url':'/'}], 'tags':['Acceso'], 'summary':'Inicializar cookies y protección CSRF', 'security':[], 'responses':{'204':{'description':'Cookies emitidas'}}}}
for path, methods in spec['paths'].items():
    for method, operation in methods.items():
        if path.startswith('/admin/') and method in ('post','patch','delete','put'):
            operation.setdefault('parameters', []).append({'name':'X-XSRF-TOKEN','in':'header','required':False,'description':'Obligatorio para escrituras; Swagger y Angular lo envían automáticamente desde la cookie XSRF-TOKEN.','schema':S()})
filters={'customers':['status'],'products':['status'],'features':['product_id'],'plans':['product_id','status','deployment'],'plan-versions':['plan_id'],'licenses':['product_id','customer_id','status','deployment'],'installations':['license_id','status'],'subscriptions':['license_id','status'],'payments':['license_id'],'releases':['product_id']}
for resource, fields in filters.items():
    for field in fields:
        spec['paths']['/admin/'+resource]['get']['parameters'].append({'name':field,'in':'query','schema':U if field.endswith('_id') else E('local','cloud') if field=='deployment' else S()})
# Typed responses for the Angular client. Database aggregate numerics may be strings.
N=lambda: {'oneOf':[I(),S(pattern='^[0-9]+$')]}
nullable_date={**D,'nullable':True}
created={'id':U,'created_at':D}
updated={**created,'updated_at':D}
rows={
 'customers':O({**updated,'name':S(),'email':S(nullable=True),'tax_id':S(nullable=True),'status':E('active','suspended')}),
 'products':O({**updated,'code':S(),'name':S(),'description':S(nullable=True),'status':status}),
 'features':O({**created,'product_id':U,'code':S(),'name':S(),'kind':E('boolean','limit')}),
 'plans':O({**updated,'product_id':U,'code':S(),'name':S(),'deployment':E('local','cloud'),'status':status}),
 'plan-versions':O({**created,'plan_id':U,'version':I(1),'price_minor':N(),'currency':S(),'billing_cycle':E('once','monthly','yearly','trial'),'max_installations':I(1),'entitlements':{'type':'object','additionalProperties':{'oneOf':[{'type':'boolean'},I()]}}}),
 'installations':O({**created,'license_id':U,'client_id':U,'label':S(nullable=True),'status':E('active','revoked'),'last_seen_at':nullable_date}),
 'subscriptions':O({**updated,'license_id':U,'status':E('active','cancelled'),'next_due_at':D}),
 'payments':O({**created,'license_id':U,'amount_minor':N(),'currency':S(),'reference':S(),'paid_at':D}),
 'releases':O({**created,'product_id':U,'version':S(),'notes':S(nullable=True),'sha256':S(nullable=True)}),
 'audit':O({'id':N(),'actor_id':{'type':'integer','nullable':True},'action':S(),'target_id':{**U,'nullable':True},'details':{'type':'object','additionalProperties':True},'created_at':D}),
}
rows['licenses']=O({**updated,'customer_id':U,'plan_version_id':U,'key_hint':S(),'status':E('active','suspended','revoked'),'starts_at':D,'expires_at':nullable_date,'product_id':U,'deployment':E('local','cloud'),'plan_code':S(),'version':I(1),'billing_cycle':E('once','monthly','yearly','trial'),'price_minor':N(),'currency':S(),'max_installations':I(1),'entitlements':rows['plan-versions']['properties']['entitlements'],'product_code':S(),'product_status':status,'customer_status':E('active','suspended'),'active_installations':N()})
for resource,row in rows.items():
    row['required']=list(row['properties'])
    path='/admin/'+resource
    page=O({'data':{'type':'array','items':row},'current_page':I(1),'last_page':I(1),'per_page':I(1),'total':I()},['data','current_page','last_page','per_page','total'])
    for p,m,c,shape in [(path,'get','200',page),(path+'/{id}','get','200',row),(path,'post','201',row),(path+'/{id}','patch','200',row)]:
        if resource=='licenses' and m=='post': continue
        if m in spec['paths'].get(p,{}): spec['paths'][p][m]['responses'][c]['content']['application/json']['schema']=shape
spec['paths']['/admin/licenses']['post']['responses']['201']['content']['application/json']['schema']=O({'license':rows['licenses'],'activation_key':S()},['license','activation_key'])
for path in ['status','renew','change-plan']:
    method='patch' if path=='status' else 'post'
    spec['paths']['/admin/licenses/{id}/'+path][method]['responses']['200']['content']['application/json']['schema']=rows['licenses']
spec['paths']['/admin/plans/{plan}/versions']['post']['responses']['201']['content']['application/json']['schema']=rows['plan-versions']
spec['paths']['/admin/dashboard']['get']['responses']['200']['content']['application/json']['schema']=O({'customers':I(),'products':I(),'plans':I(),'active_licenses':I(),'active_installations':I(),'pending_sales':I(),'payments_by_currency':{'type':'array','items':O({'currency':S(),'total_minor':N()})}})
spec['paths']['/admin/licenses/{id}/rotate-key']['post']['responses']['200']['content']['application/json']['schema']=O({'activation_key':S()},['activation_key'])
# Commercial sales; a sale is not a license until paid.
sale=O({**updated,'customer_id':U,'plan_version_id':U,'price_minor':N(),'discount_minor':N(),'discount_reason':S(nullable=True),'total_minor':N(),'currency':S(),'status':E('pending','paid','cancelled'),'license_id':{**U,'nullable':True},'payment_id':{**U,'nullable':True},'customer_name':S(),'product_name':S(),'plan_name':S(),'deployment':E('local','cloud'),'version':I(1),'billing_cycle':E('once','monthly','yearly')})
sale_result=O({'sale':sale,'license':rows['licenses'],'activation_key':S()},['sale'])
op('/admin/sales','get','Ventas','Listar ventas')
spec['paths']['/admin/sales']['get']['parameters']=[{'name':'status','in':'query','schema':E('pending','paid','cancelled')},{'name':'q','in':'query','schema':S(maxLength=150)},{'name':'page','in':'query','schema':I(1)},{'name':'per_page','in':'query','schema':I(1)}]
op('/admin/sales/{id}','get','Ventas','Consultar venta')
op('/admin/sales','post','Ventas','Registrar venta; con referencia de cobro se emite licencia y registra pago de forma atómica',{'id':U,'customer_id':U,'plan_version_id':U,'discount_minor':I(),'discount_reason':S(nullable=True),'payment_reference':S(nullable=True)},['id','customer_id','plan_version_id','discount_minor'],code='201')
op('/admin/sales/{id}/pay','post','Ventas','Confirmar cobro completo y emitir licencia',{'reference':S()},['reference'])
op('/admin/sales/{id}/cancel','post','Ventas','Cancelar venta pendiente')
op('/admin/licenses/{id}/reveal-key','post','Licencias','Consultar clave de activación cifrada; requiere contraseña del propietario',{'password':S(format='password')},['password'])
for path,method,code,shape in [('/admin/sales','get','200',O({'data':{'type':'array','items':sale},'current_page':I(1),'last_page':I(1),'total':I(),'per_page':I(1)})),('/admin/sales/{id}','get','200',sale),('/admin/sales','post','201',sale_result),('/admin/sales/{id}/pay','post','200',sale_result),('/admin/sales/{id}/cancel','post','200',sale),('/admin/licenses/{id}/reveal-key','post','200',O({'activation_key':S()}))]:
    spec['paths'][path][method]['responses'][code]['content']['application/json']['schema']=shape
spec['paths']['/admin/sales']['post']['responses']['200']={'description':'Solicitud de venta ya procesada; no crea otro cobro ni licencia','content':{'application/json':{'schema':sale_result}}}
# List query contract shared with Angular v1.4.
sort_fields = {'customers': ['name'], 'products': ['name', 'code'], 'features': ['name', 'code'], 'plans': ['name', 'code'], 'plan-versions': ['version', 'price_minor'], 'licenses': ['expires_at', 'product_code', 'plan_code'], 'installations': ['label', 'last_seen_at'], 'subscriptions': ['next_due_at'], 'payments': ['paid_at', 'amount_minor'], 'releases': ['version'], 'audit': ['action'], 'sales': ['customer_name', 'product_name', 'total_minor', 'discount_minor']}
for resource, fields in sort_fields.items():
    params=spec['paths']['/admin/'+resource]['get'].setdefault('parameters',[])
    names={p['name'] for p in params}
    additions=[('page',I(1)),('per_page',{'type':'integer','minimum':1,'maximum':100}),('q',S(maxLength=150)),('sort',E('created_at',*fields)),('direction',E('asc','desc')),('from',D),('until',D)]
    if resource=='licenses': additions.append(('validity',E('expired','expiring','permanent')))
    if resource=='sales': additions.extend([('customer_id',U),('product_id',U),('deployment',E('local','cloud'))])
    for name,schema in additions:
        if name not in names: params.append({'name':name,'in':'query','schema':schema,'description':{'from':'Inicio inclusivo','until':'Fin exclusivo','q':'Búsqueda global literal','validity':'Vencidas, vencen en 30 días o permanentes (activas)'}.get(name,'Filtro u orden del listado')})
# v1.6: owner workspaces, reports and paid renewals.
for kind in ['customers','products']:
    op('/admin/profiles/'+kind+'/{id}','get','Fichas','Ficha integral de '+kind)
    # Actual route accepts either kind; these concrete paths document both options.
    spec['paths']['/admin/profiles/'+kind+'/{id}']['get']['responses']['200']['content']['application/json']['schema']=O({'entity':rows[kind],'counts':{'type':'object','additionalProperties':I()},'paid':{'type':'array','items':O({'currency':S(),'total_minor':N()})},'pending':{'type':'array','items':O({'currency':S(),'total_minor':N()})}})
op('/admin/reports','get','Reportes','Cobros mensuales UTC por moneda y producto; pendientes globales')
spec['paths']['/admin/reports']['get']['parameters']=[{'name':'months','in':'query','schema':{'type':'integer','minimum':1,'maximum':24,'default':12}}]
op('/admin/alerts','get','Alertas','Vencimientos, cobros pendientes e instalaciones sin validación reciente')
op('/admin/licenses/{id}/renewal-quote','get','Renovaciones','Consultar precio contratado y vencimiento estimado')
op('/admin/licenses/{id}/renewal-payment','post','Renovaciones','Registrar pago confirmado y extender licencia recurrente, con idempotencia',{'id':U,'plan_version_id':U,'previous_expires_at':D,'discount_minor':I(),'discount_reason':S(nullable=True),'reference':S()},['id','plan_version_id','previous_expires_at','discount_minor','reference'],code='201')
renewal=O({'id':U,'license_id':U,'plan_version_id':U,'payment_id':U,'previous_expires_at':D,'expires_at':D,'price_minor':N(),'discount_minor':N(),'discount_reason':S(nullable=True),'currency':S(),'created_at':D})
post=spec['paths']['/admin/licenses/{id}/renewal-payment']['post'];post['responses']['201']['content']['application/json']['schema']=renewal;post['responses']['200']={'description':'Renovación previamente procesada','content':{'application/json':{'schema':renewal}}};post['parameters'].append({'name':'X-XSRF-TOKEN','in':'header','schema':S()})
spec['paths']['/admin/licenses/{id}/renewal-quote']['get']['responses']['200']['content']['application/json']['schema']=O({'license_id':U,'product_code':S(),'plan_code':S(),'plan_version_id':U,'price_minor':N(),'currency':S(),'billing_cycle':E('monthly','yearly'),'previous_expires_at':D,'estimated_expires_at':D})
op('/admin/renewals','get','Renovaciones','Listar historial de renovaciones')
op('/admin/renewals/{id}','get','Renovaciones','Consultar renovación')
spec['paths']['/admin/renewals']['get']['responses']['200']['content']['application/json']['schema']=O({'data':{'type':'array','items':renewal},'current_page':I(1),'last_page':I(1),'per_page':I(1),'total':I()})
spec['paths']['/admin/renewals/{id}']['get']['responses']['200']['content']['application/json']['schema']=renewal
spec['paths']['/admin/renewals']['get']['parameters']=[{'name':n,'in':'query','schema':schema} for n,schema in [('page',I(1)),('per_page',{'type':'integer','minimum':1,'maximum':100}),('q',S(maxLength=150)),('sort',E('created_at','expires_at','price_minor')),('direction',E('asc','desc')),('from',D),('until',D),('license_id',U)]]
for resource in ['installations','payments','subscriptions','renewals']:
    for field in ['customer_id','product_id']:
        spec['paths']['/admin/'+resource]['get']['parameters'].append({'name':field,'in':'query','schema':U})
spec['paths']['/admin/installations']['get']['parameters'].append({'name':'connectivity','in':'query','schema':E('stale','recent')})
spec['paths']['/admin/plan-versions']['get']['parameters'].append({'name':'product_id','in':'query','schema':U})
# v1.7: owner-only persistent notification inbox.
notice_types=['license_expired','license_expiring','sale_pending','installation_stale','activation_rejected','runtime_conflict','device_pending','installation_activated','license_issued','sale_paid','renewal_paid','payment_recorded','release_created']
notice=O({'id':I(1),'type':E(*notice_types),'kind':E('alert','event'),'priority':E('critical','high','medium','info'),'title':S(),'body':S(),'resource':S(),'entity_id':U,'customer_id':{**U,'nullable':True},'product_id':{**U,'nullable':True},'created_at':D,'read_at':{**D,'nullable':True},'resolved_at':{**D,'nullable':True},'archived_at':{**D,'nullable':True}})
prefs=O({'lead_days':{'type':'integer','enum':[1,7,30]},'muted_types':{'type':'array','items':E(*notice_types)},'synced_at':{**D,'nullable':True}})
summary=O({'unread':I(),'open_alerts':I(),'critical':I(),'recent':{'type':'array','items':notice},'attention':{'type':'array','items':notice},'synced_at':{**D,'nullable':True}})
for path,method,title,props,required,shape in [
('/admin/notifications','get','Historial paginado',None,[],O({'data':{'type':'array','items':notice},'current_page':I(1),'last_page':I(1),'per_page':I(1),'total':I()})),
('/admin/notifications/summary','get','Contadores, novedades y alertas prioritarias',None,[],summary),
('/admin/notifications/preferences','get','Consultar preferencias',None,[],prefs),
('/admin/notifications/preferences','patch','Guardar preferencias',{'lead_days':{'type':'integer','enum':[1,7,30]},'muted_types':{'type':'array','items':E(*notice_types)}},['lead_days','muted_types'],prefs),
('/admin/notifications/refresh','post','Comprobar condiciones e importar eventos',None,[],summary),
('/admin/notifications/read-all','post','Marcar todas las visibles como leídas',None,[],O({'updated':I()})),
('/admin/notifications/{id}','patch','Leer, marcar no leída, archivar o restaurar',{'action':E('read','unread','archive','restore')},['action'],notice)]:
    op(path,method,'Notificaciones',title,props,required)
    operation=spec['paths'][path][method]
    operation['responses']['200']['content']['application/json']['schema']=shape
    if '{id}' in path: operation['parameters'][0]['schema']=I(1)
    if method in ('post','patch'): operation.setdefault('parameters',[]).append({'name':'X-XSRF-TOKEN','in':'header','schema':S(),'description':'CSRF requerido; Swagger y Angular lo envían automáticamente.'})
spec['paths']['/admin/notifications']['get']['parameters']=[{'name':n,'in':'query','schema':schema} for n,schema in [('page',I(1)),('per_page',{'type':'integer','minimum':1,'maximum':100}),('state',E('all','unread','open','resolved','archived')),('kind',E('alert','event')),('priority',E('critical','high','medium','info')),('type',E(*notice_types)),('customer_id',U),('product_id',U),('q',S(maxLength=150))]]
spec['paths']['/admin/alerts']['get']['deprecated']=True
spec['info']['version']='1.9.0'
for path,title,props,required,code,shape in [
('/admin/licenses/{id}/cloud-ticket','Autorizar instalación Cloud (15 minutos, un solo uso)',{'client_id':U,'public_key':S(minLength=43,maxLength=43),'password':S(format='password')},['client_id','public_key','password'],'201',O({'id':U,'activation_key':S(),'expires_at':D})),
('/admin/licenses/{id}/cloud-ticket/revoke','Cancelar autorizaciones Cloud pendientes',{'password':S(format='password')},['password'],'200',O({'revoked':I()}))]:
    op(path,'post','Licencias',title,props,required,code=code)
    item=spec['paths'][path]['post']
    item['responses'][code]['content']['application/json']['schema']=shape
    item['parameters'].append({'name':'X-XSRF-TOKEN','in':'header','schema':S(),'description':'CSRF requerido.'})
spec['info']['version']='2.0.0'
limits={'max_devices':I(1),'max_sessions':I(1),'max_sessions_per_user':I(1)}
for k in ('plan-versions','licenses'):
    rows[k]['properties'].update({n:{**v,**({'nullable':True} if k=='plan-versions' else {})} for n,v in limits.items()})
planop=spec['paths']['/admin/plans/{plan}/versions']['post']['requestBody']['content']['application/json']['schema']
planop['properties'].update(limits)
validate=spec['paths']['/licensing/validate']['post']['requestBody']['content']['application/json']['schema']
validate['properties'].update({'runtime_id':U,'runtime_public_key':S(minLength=43,maxLength=43),'runtime_signature':S(minLength=86,maxLength=86)});validate['required'].extend(['runtime_id','runtime_public_key','runtime_signature'])
spec['paths']['/licensing/validate']['post']['summary']='Renovar autorización exclusiva del runtime (protocolo 2.0)'
spec['paths']['/licensing/activate']['post']['description']='La autorización de activación no autoriza operaciones. Debe validarse un runtime y abrir una sesión de dispositivo.'
common={**validate['properties'],'device_id':U,'device_public_key':S(minLength=43,maxLength=43),'device_signature':S(minLength=86,maxLength=86)}
for suffix,title,extra,code in [('devices/register','Solicitar registro de dispositivo',{'label':S(maxLength=150)},'201'),('sessions/open','Abrir sesión',{'session_id':U,'user_ref':S(maxLength=128)},'201'),('sessions/heartbeat','Renovar sesión',{'session_id':U,'user_ref':S(maxLength=128)},'200'),('sessions/close','Cerrar sesión',{'session_id':U,'user_ref':S(maxLength=128)},'204')]:
    props={**common,**extra};op('/licensing/'+suffix,'post','API de productos',title,props,list(props),'InstallationToken',code=code)
    item=spec['paths']['/licensing/'+suffix]['post'];item['description']='Firmas Ed25519 de instalación, runtime y dispositivo sobre el mensaje canónico de docs/INTEGRACION.md.'
    if code!='204':
        shape=O({'device_id':U,'status':E('pending','active','revoked')}) if suffix=='devices/register' else O({'session_id':U,'lease':S(),'expires_at':D})
        item['responses'][code]['content']['application/json']['schema']=shape
        if code=='201': item['responses']['200']=item['responses']['201']
for kind in ('devices','sessions'):
    path='/admin/access/'+kind;op(path,'get','Acceso de productos','Listar '+kind)
    spec['paths'][path]['get']['parameters']=[{'name':n,'in':'query','schema':v} for n,v in [('license_id',U),('installation_id',U),('status',E('pending','active','revoked') if kind=='devices' else E('active','closed','expired')),('q',S(maxLength=150)),('page',I(1)),('per_page',I(1))]]
op('/admin/access/summary','get','Acceso de productos','Consultar cupos y sesiones')
spec['paths']['/admin/access/summary']['get']['parameters']=[{'name':'license_id','in':'query','schema':U}]
for suffix,title in [('devices/{id}/approve','Autorizar dispositivo'),('devices/{id}/revoke','Revocar dispositivo'),('sessions/{id}/close','Cerrar sesión')]:
    op('/admin/access/'+suffix,'post','Acceso de productos',title,code='204')
    spec['paths']['/admin/access/'+suffix]['post']['parameters'].append({'name':'X-XSRF-TOKEN','in':'header','schema':S(),'description':'CSRF requerido.'})
spec['info']['version']='2.1.0'
validate['properties']['hardware_digest']=S(pattern='^[a-f0-9]{64}$',description='Identidad de equipo SHA-256 firmada; obligatoria en protocolo 2.1.')
validate['required'].append('hardware_digest')
spec['paths']['/licensing/validate']['post']['summary']='Renovar autorización exclusiva del runtime (protocolo 2.1)'
spec['paths']['/licensing/activate']['post']['requestBody']['content']['application/json']['schema']['properties']['distribution_id']=U
spec['paths']['/licensing/activate']['post']['description']+=' Cuando un producto Local tiene paquetes publicados, distribution_id es obligatorio y se añade al mensaje firmado.'
spec['components']['securitySchemes']['DownloadToken']={'type':'http','scheme':'bearer','description':'Código de descarga de un solo uso, no credencial de instalación.'}
for path,title in [('releases','Listar paquetes'),('downloads','Historial de descargas')]:
    op('/admin/distribution/'+path,'get','Distribución',title)
op('/admin/distribution/licenses','get','Distribución','Buscar licencias Local autorizadas')
op('/admin/distribution/releases/{id}/upload','post','Distribución','Publicar ZIP privado e inmutable',code='201')
spec['paths']['/admin/distribution/releases/{id}/upload']['post']['requestBody']={'required':True,'content':{'multipart/form-data':{'schema':O({'package':S(format='binary'),'password':S(format='password')},['package','password'])}}}
op('/admin/distribution/releases/{id}/withdraw','post','Distribución','Retirar paquete',{'password':S(format='password')},['password'],code='204')
op('/admin/distribution/releases/{id}/issue','post','Distribución','Emitir código individual',{'password':S(format='password'),'license_id':U},['password','license_id'],code='201')
op('/admin/distribution/downloads/{id}/revoke','post','Distribución','Revocar código',{'password':S(format='password')},['password'],code='204')
op('/distribution/download','post','Distribución','Descargar TAR personalizado (consume el código)',auth='DownloadToken')
spec['paths']['/distribution/download']['post']['responses']['200']['content']={'application/x-tar':{'schema':S(format='binary')}}
op('/admin/installations/{id}/transfer','post','Instalaciones','Revocar instalación y preparar transferencia',{'password':S(format='password'),'reason':S(maxLength=300)},['password','reason'])
for name, filters in {'releases':{'product_id':U,'release_id':U,'q':S()},'downloads':{'license_id':U,'release_id':U,'status':E('pending','used','revoked','expired')},'licenses':{'product_id':U,'q':S()}}.items():
    spec['paths']['/admin/distribution/'+name]['get']['parameters']=[{'name':key,'in':'query','required':name=='licenses' and key=='product_id','schema':value} for key,value in {**filters,'page':I(1),'per_page':I(1)}.items()]
spec['info']['version']='2.2.0'
op('/health','get','Operación','Disponibilidad de base de datos, firma y Scheduler',auth=None)
op('/admin/security/sessions','get','Seguridad','Listar sesiones administrativas y estado 2FA')
op('/admin/security/sessions/revoke-others','post','Seguridad','Revocar otras sesiones',code='204')
op('/admin/security/sessions/{id}/revoke','post','Seguridad','Revocar sesión administrativa',code='204')
Path(__file__).with_name('openapi.json').write_text(json.dumps(spec,ensure_ascii=False,indent=2)+'\n')
