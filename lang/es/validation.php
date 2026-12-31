<?php

// Without this file the panel and the products received "validation.required" instead of a message.
return [
    'after' => 'La fecha de :attribute debe ser posterior a :date.',
    'array' => 'El dato :attribute debe ser una lista.',
    'before' => 'La fecha de :attribute debe ser anterior a :date.',
    'between' => ['numeric' => 'El dato :attribute debe estar entre :min y :max.', 'string' => 'El dato :attribute debe tener entre :min y :max letras.', 'array' => 'El dato :attribute debe tener entre :min y :max elementos.', 'file' => 'El archivo debe pesar entre :min y :max KB.'],
    'boolean' => 'El dato :attribute debe ser sí o no.',
    'date' => 'La fecha de :attribute no es válida.',
    'distinct' => 'El dato :attribute está repetido.',
    'email' => 'El correo no es válido.',
    'file' => 'Elige un archivo.',
    'in' => 'El valor de :attribute no es válido.',
    'integer' => 'El dato :attribute debe ser un número entero.',
    'max' => ['numeric' => 'El dato :attribute no puede ser mayor que :max.', 'string' => 'El dato :attribute no puede tener más de :max letras.', 'array' => 'El dato :attribute no puede tener más de :max elementos.', 'file' => 'El archivo no puede pesar más de :max KB.'],
    'min' => ['numeric' => 'El dato :attribute debe ser al menos :min.', 'string' => 'El dato :attribute debe tener al menos :min letras.', 'array' => 'El dato :attribute debe tener al menos :min elementos.', 'file' => 'El archivo debe pesar al menos :min KB.'],
    'numeric' => 'El dato :attribute debe ser un número.',
    'present' => 'Falta el dato :attribute.',
    'regex' => 'El formato de :attribute no es válido.',
    'required' => 'Falta el dato :attribute.',
    'size' => ['numeric' => 'El dato :attribute debe ser :size.', 'string' => 'El dato :attribute debe tener :size letras.', 'array' => 'El dato :attribute debe tener :size elementos.', 'file' => 'El archivo debe pesar :size KB.'],
    'string' => 'El dato :attribute debe ser texto.',
    'uploaded' => 'No se pudo subir el archivo. Puede que pese más de lo que permite el servidor.',
    'uuid' => 'El identificador :attribute no es válido.',

    'attributes' => [
        'name' => 'nombre', 'email' => 'correo', 'tax_id' => 'RUC o documento', 'password' => 'contraseña', 'code' => 'código', 'description' => 'descripción',
        'status' => 'estado', 'kind' => 'tipo', 'deployment' => 'dónde funciona', 'price_minor' => 'precio', 'currency' => 'moneda', 'billing_cycle' => 'cada cuánto se paga',
        'max_installations' => 'equipos', 'max_devices' => 'dispositivos', 'max_sessions' => 'usuarios a la vez', 'max_sessions_per_user' => 'conexiones por usuario', 'entitlements' => 'funciones',
        'customer_id' => 'cliente', 'product_id' => 'producto', 'plan_version_id' => 'plan', 'license_id' => 'licencia', 'starts_at' => 'inicio', 'expires_at' => 'vencimiento',
        'amount_minor' => 'monto', 'reference' => 'referencia del pago', 'payment_reference' => 'referencia del pago', 'paid_at' => 'pago', 'discount_minor' => 'descuento', 'discount_reason' => 'motivo del descuento',
        'reason' => 'motivo', 'version' => 'versión', 'notes' => 'novedades', 'package' => 'archivo', 'from' => 'inicio', 'until' => 'fin', 'q' => 'búsqueda',
        'client_id' => 'identificador de la instalación', 'public_key' => 'clave pública', 'activation_key' => 'clave de activación', 'key' => 'clave', 'product' => 'producto', 'label' => 'nombre del equipo',
        'activation_help' => 'indicaciones para el cliente', 'prefix' => 'inicio de las claves', 'trial_days' => 'días de prueba', 'offline_days' => 'días sin Internet', 'devices' => 'equipos',
    ],
];
