jQuery(function($){
    var frame;
    $('#ark-saas-choose-icon').on('click', function(e){
        e.preventDefault();
        if(frame){frame.open();return;}
        frame = wp.media({title:ArkSaaSAppStudio.chooseTitle,button:{text:ArkSaaSAppStudio.chooseButton},multiple:false,library:{type:'image'}});
        frame.on('select',function(){
            var item=frame.state().get('selection').first().toJSON();
            $('#ark-saas-icon-id').val(item.id);
            $('#ark-saas-icon-preview').attr('src',item.url).prop('hidden',false);
            $('#ark-saas-icon-placeholder').hide();
        });
        frame.open();
    });
    $('#ark-saas-clear-icon').on('click',function(e){
        e.preventDefault();
        $('#ark-saas-icon-id').val('0');
        $('#ark-saas-icon-preview').attr('src','').prop('hidden',true);
        $('#ark-saas-icon-placeholder').show();
    });
});