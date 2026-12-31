'use strict'
const fs=require('node:fs'),http=require('node:http'),https=require('node:https')
const endpoint='127.0.0.1'
const server=https.createServer({key:fs.readFileSync('localhost.key'),cert:fs.readFileSync('localhost.pem')},(request,response)=>{
 if(request.headers.host!=='127.0.0.1:8443'||!request.url.startsWith('/')){response.writeHead(421);return response.end()}
 const proxy=http.request({host:endpoint,port:8088,method:request.method,path:request.url,headers:request.headers},res=>{
  response.writeHead(res.statusCode,res.headers)
  res.pipe(response)
 })
 proxy.on('error',()=>{response.writeHead(502);response.end()})
 request.pipe(proxy)
})
server.listen(8443,endpoint,()=>fs.writeFileSync('tls-ready','ok'))
