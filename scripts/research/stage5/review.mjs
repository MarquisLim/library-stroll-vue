import http from 'node:http'
import { randomBytes } from 'node:crypto'
import { readFileSync } from 'node:fs'
import { catalog, read } from './bridge.mjs'
import { session, pack } from './labels.mjs'

const [role='A',file] = process.argv.slice(2).filter(arg=>!arg.startsWith('--'))
const {run,tasks:queue,records,accept} = session(role)
const tasks=process.argv.includes('--pilot')?queue.filter(t=>t.kind==='lake'||run.questions.some(q=>q.sample==='pilot'&&q.group===t.group)):queue
if (file) {
    accept(read(file))
    console.log('Импортировано ответов',records[role].length)
    process.exit(0)
}
const token = randomBytes(24).toString('hex')
const origin = 'http://127.0.0.1:8795'
const base = '/'+token+'/'
const html = readFileSync(new URL('review.html',import.meta.url))
const server = http.createServer(async (req,res)=>{
    res.setHeader('Cache-Control','no-store')
    res.setHeader('Referrer-Policy','no-referrer')
    res.setHeader('X-Content-Type-Options','nosniff')
    res.setHeader('Content-Security-Policy',"default-src 'self'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'")
    const send=(status,data,type='application/json')=>{
        res.writeHead(status,{'Content-Type':type})
        res.end(Buffer.isBuffer(data)?data:JSON.stringify(data))
    }
    if (!req.url.startsWith(base) || req.headers.host!==origin.slice(7)
        || (req.method!=='GET' && req.headers.origin!==origin)) return send(403,null)
    const route=req.url.slice(base.length)
    try {
        if (!route) return send(200,html,'text/html; charset=UTF-8')
        if (route==='export') return send(200,pack(run,role,records[role]))
        if (route==='next') {
            const done=new Set(records[role].filter(r=>tasks.some(t=>t.key===r.key)).map(r=>r.key))
            const t=tasks.find(x=>!done.has(x.key))
            return send(200,{done:done.size,total:tasks.length,role,alias:records[role][0]?.alias,
                task:t && {key:t.key,query:t.query,required:t.required,kind:t.kind,credit:t.credit,anchor:!!t.anchor}})
        }
        if (route==='save' && req.method==='POST') {
            req.setEncoding('utf8')
            let body=''
            for await(const chunk of req) {
                body+=chunk
                if (body.length>4096) return send(413,null)
            }
            const {key,alias,grade,reason,condition}=JSON.parse(body)
            const t=tasks.find(x=>x.key===key)
            if (!t) return send(404,null)
            accept(pack(run,role,[{...t,alias,grade,reason,condition}]))
            return send(200,true)
        }
        const task=tasks.find(t=>route==='image/'+t.key) ?? tasks.find(t=>route==='anchor/'+t.key)?.anchor
        if (!task) return send(404,null)
        const img=catalog(String.raw`
            $w=app(AssistantArtworkSearch::class)->visible(collect([$input['id']]),$user,true)->firstOrFail();
            $m=$w->getFirstMedia('artworks');
            $snap=app(\App\Services\AiService\AssistantRagContext::class)->visualSnapshot($w);
            if (!$snap['vision'] || $snap['revision']!==$input['revision'] || $m->uuid!==$input['media']
                || !in_array($m->mime_type,['image/jpeg','image/webp','image/png','image/avif'])) exit(3);
            $bytes=file_get_contents($m->getPath());
            if(hash('sha256',$bytes)!==$input['sha']) exit(3);
            $out=[$m->mime_type,base64_encode($bytes)];
        `,task)
        send(200,Buffer.from(img[1],'base64'),img[0])
    } catch(err) {
        send(422,route==='save'?err.message:'Работа недоступна или изменилась')
    }
})
server.listen(8795,'127.0.0.1',()=>console.log(origin+base))
