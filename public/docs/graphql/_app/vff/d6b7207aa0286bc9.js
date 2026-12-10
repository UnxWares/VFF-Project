{
					__sveltekit_e8b4cx = {
						base: new URL("..", location).pathname.slice(0, -1),
						version: "1796917130891",
						assets: "/docs/graphql"
					};

					const element = document.currentScript.parentElement;

					import("/docs/graphql/_app/immutable/entry/start.CS_AtC9x.js").then(async (kit) => {
						kit.init(__sveltekit_e8b4cx);
						const app = await import("/docs/graphql/_app/immutable/entry/app.DDKRzOu6.js");
						kit.start(app, element, {
							node_ids: [0, 7],
							data: [null,null],
							form: null,
							error: null
						});
					});
				}
