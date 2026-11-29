"""Offline check of the chatbot retrieval (mirrors private/app/rag.php). Run: python3 tools/rag_check.py"""
import json,re,math
D=json.load(open(__import__('os').path.join(__import__('os').path.dirname(__file__),'..','private','app','rag_data.json')))
STOP=set(D['stop']); LEX={}
for c,ws in D['lex'].items():
    for w in ws: LEX[w]=c

PREFIX=sorted(["makapag","nakapag","magpa","pagpa","nagpa","mag","nag","pag","mo","ma","na","ipa","pa","ka","i"],key=len,reverse=True)
GENERIC={"c_how","c_what","c_who","c_can","c_cannot","c_exist"}
def tokens(s):
    s=s.lower()
    for p,r in D['phrases']: s=re.sub(p,r,s)
    s=re.sub(r'(?<=[a-zñ])-(?=[a-zñ])','',s)
    out=[]
    for w in re.findall(r'[a-z0-9ñ]+',s):
        if len(w)<2 or w in STOP: continue
        if w in LEX: out.append(LEX[w]); continue
        st=w[:-1] if len(w)>4 and w.endswith('s') and not w.endswith('ss') else w
        if st in LEX: out.append(LEX[st]); continue
        hit=None
        for p in PREFIX:
            if st.startswith(p) and len(st)-len(p)>=3 and st[len(p):] in LEX: hit=LEX[st[len(p):]]; break
        out.append(hit or st)
    return out
CH=[]
for f in D['faq']:
    txt=' '.join([f['kw'],f['kw'],f['title'],f['title']]+list(f['text'].values()))
    tags={t for t in tokens(f['kw']+' '+f['title']) if t.startswith('c_')}
    CH.append((f['id'],tokens(txt),tags))
N=len(CH); df={}; dft={}
for _,t,g in CH:
    for k in set(t): df[k]=df.get(k,0)+1
    for k in g: dft[k]=dft.get(k,0)+1
avg=sum(len(t) for _,t,_ in CH)/N
def search(q):
    qt=set(tokens(q)); res=[]
    for id,t,g in CH:
        tf={}
        for k in t: tf[k]=tf.get(k,0)+1
        tag=0; spec=0
        for c in qt & g:
            w=math.log(1+N/dft[c])*(0.5 if c in GENERIC else 1); tag+=w
            if c not in GENERIC: spec+=1
        bm=0
        for k in qt:
            if k in tf:
                idf=math.log(1+(N-df[k]+.5)/(df[k]+.5)); bm+=idf*(tf[k]*2.5)/(tf[k]+1.5*(0.25+0.75*len(t)/avg))
        res.append((round(tag+0.3*bm,2) if spec else 0.0,id))
    res.sort(reverse=True); return qt,res[:3]
tests=[
 "How do I create an account?","paano gumawa ng account","unsaon pag-himo og account","How can I register?","Paano mag-register sa DOCheck",
 "unsaon pag-rehistro","Where is the RHU?","saan ang RHU Cantilan","asa ang RHU","diin ang health office",
 "I forgot my password","nakalimutan ko ang password","nalimtan nako ang akong password","How do I log in?","unsaon pag-login",
 "Can I register if I live in Davao but have PhilHealth?","pwede ba ako kung taga ibang lugar pero may PhilHealth","pwede ba ko kung taga-Davao pero naa koy PhilHealth",
 "I registered but cannot log in","nag-register ako pero hindi pa ako makapag-login","nagrehistro ko pero dili pa ko makasulod",
 "Is my data safe?","ligtas ba ang aking personal na impormasyon","luwas ba ang akong personal nga datos",
 "What is YAKAP?","ano ang YAKAP","unsa ang YAKAP","Which facilities can I register YAKAP?",
 "How do I see doctor schedule","paano makita ang iskedyul ng doktor","unsaon pagtan-aw sa iskedyul sa doktor",
 "How to change my password","paano palitan ang password ko","unsaon pag-usab sa akong password",
 "What is the capital of France?","How much is the consultation fee?","I have a fever what should I take","weather in Cantilan today",
 "Who can use this system?","sino ang pwedeng gumamit","kinsa ang pwede mogamit",
 "Which barangays are covered?","unsang mga barangay ang sakop","what can you do",
]
for q in tests:
    qt,r=search(q); print(f"{q[:55]:55} -> {r[0][1]:14}{r[0][0]:5} | {r[1][1]}:{r[1][0]}  {'REFUSE' if r[0][0]<=0 else ''}")
