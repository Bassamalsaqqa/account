const { chromium } = require('../checks/node_modules/playwright')
module.exports=()=>chromium.launch({chromiumSandbox:true,args:['--renderer-process-limit=2','--disable-gpu','--num-raster-threads=1'],executablePath:process.env.CHROME_BIN})
