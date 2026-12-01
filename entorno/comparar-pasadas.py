"""
Compara dos pasadas completas de la suite y lista los casos que cambian de estado.

Uso, desde la raíz del entorno:
    python3 test/entorno/comparar-pasadas.py <pasada de referencia> <pasada nueva>

Cada pasada es un directorio de quality/validation/pasadas/ con php-unit.xml, php-int.xml (JUnit de PHPUnit),
js.json (Jest --json) y e2e.json (Playwright, informe json).
"""
import sys, json, xml.etree.ElementTree as ET
ref, new = sys.argv[1], sys.argv[2]
def junit(p):
    r={}
    for tc in ET.parse(p).getroot().iter('testcase'):
        k=tc.get('class','')+'::'+tc.get('name','')
        st='verde'
        for c in tc:
            if c.tag in ('failure','error'): st='rojo'
            elif c.tag=='skipped': st='omitida'
        r[k]=st
    return r
def jest(p):
    r={}
    for s in json.load(open(p))['testResults']:
        for a in s['assertionResults']:
            r[s['name'].split('/test/')[-1]+'::'+a['fullName']]={'passed':'verde','failed':'rojo'}.get(a['status'],'omitida')
    return r
def e2e(p):
    r={}
    def walk(su,path):
        for s in su.get('suites',[]): walk(s,path+[s.get('title','')])
        for sp in su.get('specs',[]):
            for t in sp.get('tests',[]):
                k=sp.get('file','')+'::'+' > '.join(path[1:]+[sp['title']])+' ['+t.get('projectName','')+']'
                r[k]={'expected':'verde','unexpected':'rojo','flaky':'verde','skipped':'omitida'}.get(t.get('status'),t.get('status'))
    for s in json.load(open(p))['suites']: walk(s,[s.get('title','')])
    return r
for nombre,f,fn in [('PHP unitario','php-unit.xml',junit),('PHP integración','php-int.xml',junit),('JS','js.json',jest),('E2E','e2e.json',e2e)]:
    a=fn(ref+'/'+f); b=fn(new+'/'+f)
    cambios=[(k,a.get(k,'(no estaba)'),b.get(k,'(no está)')) for k in sorted(set(a)|set(b)) if a.get(k)!=b.get(k)]
    print(f'== {nombre}: {len(b)} pruebas; verdes {sum(v=="verde" for v in b.values())}, rojas {sum(v=="rojo" for v in b.values())}; cambios {len(cambios)}')
    for k,x,y in cambios: print(f'   {x} -> {y}: {k}')
