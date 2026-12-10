# OpenID Connect para Akaunting

Módulo independente da LibreCode Coop para autenticar usuários do Akaunting por um provedor OIDC, sem patch no core. A versão 0.1.0 é uma prévia de desenvolvimento, não uma release homologada.

O módulo oferece múltiplos provedores, Discovery, Authorization Code + PKCE S256, validação de assinatura/issuer/audience/nonce, UserInfo vinculado ao sub, filtro de grupos, MFA no provedor com ACR/max_age opcionais, associação a contas nativas, sessões, expiração e revogação, logout local/remoto e Back-Channel Logout, auditoria e administração em português e inglês.

## Instalação e configuração

Siga o [guia operacional detalhado](installation.md). Em homologação, use PHP 8.3+, Composer, banco descartável e uma cópia íntegra do core. Instale a revisão escolhida em modules/Oidc, declare o pacote no Composer da aplicação, confirme a descoberta do service provider e execute somente a migração do módulo. Revise o lock e os avisos de segurança. Não modifique o core nem elimine tabelas. Configure a URL HTTPS canônica, origens exatas do IdP e IDs locais dos administradores e da conta de recuperação no ambiente. Comece com AKAUNTING_OIDC_ENABLED=false e AKAUNTING_OIDC_ALLOW_JIT=false.

Entre no Akaunting com a conta local administrativa e abra /oidc/admin. Cadastre o cliente confidencial, issuer, discovery, segredo, algoritmo, escopos e opções. Copie os endereços de callback e logout do painel para o provedor; use um identificador como nextcloud. O nome do botão pode ser "Continuar com Nextcloud". Confirme metadados/chaves antes de habilitar.

Vincule explicitamente issuer/sub ao ID numérico da conta já existente. Não associe pelo e-mail. Mantenha as empresas e papéis nativos. A conta precisa estar habilitada e pertencer a uma empresa habilitada. Ative o OIDC após testar o acesso local de recuperação em outra sessão. Teste a jornada completa do login, isolamento por empresa e logout com o IdP real antes de marcar contas como exclusivamente OIDC.

O provisionamento automático é opcional e desativado por padrão. Exige e-mail verificado, regra de grupo única, conta de provisionamento autorizada, papel não privilegiado aprovado e empresas permitidas; usa o job nativo CreateUser e respeita limites do plano. Não modifica papéis de contas existentes. Homologue o comportamento de convites/seed do Akaunting antes de habilitá-lo.

A API e o MCP continuam com autenticação nativa. A revogação de sessões OIDC não revoga tokens de API. Alterações de grupos são verificadas na próxima autenticação, salvo revogação local ou evento de logout compatível. Para desligamento imediato, desative a conta/vínculo e revogue as sessões; confirme o bloqueio na próxima requisição.

Configure o agendador para executar oidc:prune diariamente. Proteja APP_KEY, os segredos e os logs de proxy. Não registre códigos, tokens, senhas ou conteúdo de resposta do IdP. Restrinja egress e DNS aos provedores confiáveis.

Rollback: desative AKAUNTING_OIDC_ENABLED e atualize o cache de configuração. Isso invalida o login federado e restaura o login local, inclusive de contas antes exclusivamente OIDC. Mantenha as tabelas para preservar auditoria e vínculos. Não faça rollback destrutivo de migração em produção.

## Estado de validação

Testes isolados em PHP/Laravel com IdP sintético que emite JWT RSA, e testes de integração do core Akaunting 3.3.2 com a sessão nativa e o job real CreateUser (notificações em memória). Não equivalem à homologação real de Nextcloud, Authentik ou Keycloak. Consulte o [modelo de segurança e critérios de release](security.md) antes de qualquer implantação.
