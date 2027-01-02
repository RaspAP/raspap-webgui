export function initAuth() {
    console.info("RaspAP Auth module initialized");

    $('#js-auth-save').click(function() {
        var form = $('#auth-basic')[0];
        if (form.checkValidity() === false) {
            event.preventDefault();
            event.stopPropagation();
        }
        $('#auth-basic').addClass('was-validated');

        if (form.checkValidity()) {
            $('#auth-basic').submit();
        }
    });
}