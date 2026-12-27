// Inicializa Swagger UI sin JavaScript en línea (CSP).
window.addEventListener('load', () => {
  const el = document.getElementById('swagger');
  window.SwaggerUIBundle({ url: el.dataset.spec, dom_id: '#swagger', deepLinking: true, tryItOutEnabled: false, defaultModelsExpandDepth: 0 });
});
