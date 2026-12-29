// Use the app runner's installed Chrome and its sandbox. Keep the approved files byte-identical.
const {chromium} = require(process.cwd() + '/node_modules/playwright')
const launch = chromium.launch.bind(chromium)
chromium.launch = options => launch({...options,chromiumSandbox:true,args:['--renderer-process-limit=2','--disable-gpu','--num-raster-threads=1'],executablePath:process.env.CHROME_BIN})
