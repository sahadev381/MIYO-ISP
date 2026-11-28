function clickToCall(agentExt, customerNumber){
    fetch('clicktocall.php',{
        method:'POST',
        headers:{'Content-Type':'application/x-www-form-urlencoded'},
        body:`agent_ext=${agentExt}&customer_number=${customerNumber}`
    }).then(res=>res.text()).then(alert).catch(err=>alert(err));
}
