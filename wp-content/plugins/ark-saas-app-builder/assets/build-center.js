jQuery(function($){
    function renderRow($row, data){
        var status = data.status || 'queued';
        var done = status === 'completed';
        var pct = done ? (data.conclusion === 'success' ? 100 : 100) : (status === 'in_progress' ? 55 : 12);
        $row.find('.ark-build-state').text(done ? (data.conclusion || 'completed') : status.replace('_',' '));
        $row.find('.ark-build-track i').css('width', pct + '%');
        var lines = [];
        (data.jobs || []).forEach(function(job){
            lines.push(job.name + ': ' + job.status + (job.conclusion ? ' (' + job.conclusion + ')' : ''));
            (job.steps || []).forEach(function(step){
                lines.push('— ' + step.name + ': ' + (step.conclusion || step.status));
            });
        });
        $row.find('.ark-build-steps').text(lines.length ? lines.join(' · ') : (done ? 'Build finished.' : 'Waiting for GitHub Actions…'));
        $row.data('terminal', done);
        if(data.run_url){$row.find('.ark-build-run-link').attr('href',data.run_url).prop('hidden',false);}
        if(data.artifact && done && data.conclusion === 'success'){$row.find('.ark-build-download').prop('hidden',false);}
        return !done;
    }
    function poll(){
        $('.ark-build-row').each(function(){
            var $row=$(this), id=parseInt($row.data('build-id'),10);
            if($row.data('terminal')) return;
            $.post(ArkSaaSBuild.ajaxUrl,{action:'ark_saas_build_status',nonce:ArkSaaSBuild.nonce,build_id:id})
            .done(function(response){
                if(response && response.success){
                    var keepPolling=renderRow($row,response.data);
                    $row.data('polling',keepPolling);
                }else{$row.find('.ark-build-steps').text(response.data && response.data.message ? response.data.message : 'Unable to read build status.');}
            }).fail(function(xhr){
                var msg=xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
                if(msg){$row.find('.ark-build-steps').text(msg);}
            });
        });
    }
    if($('.ark-build-row').length){
        poll();
        window.setInterval(poll, ArkSaaSBuild.pollMs || 8000);
    }
});